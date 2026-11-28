<?php
declare(strict_types=1);

namespace VgpuStatus;

require_once __DIR__ . '/Nvidia.php';

function readAttribute(string $path): ?string
{
    $value = @file_get_contents($path);
    return $value === false ? null : reportedText($value);
}

function linkName(string $path): ?string
{
    $target = @readlink($path);
    return $target === false ? null : basename($target);
}

function newCard(string $pci, string $vendor, ?string $name = null): array
{
    return [
        'pci' => $pci, 'vendor' => $vendor, 'name' => $name ?? $vendor, 'driver' => null, 'driverVersion' => null,
        'gpu' => null, 'memUsed' => null, 'memTotal' => null, 'temperature' => null, 'power' => null,
        'vgpu' => null, 'mdevs' => [], 'profiles' => [], 'vfs' => [], 'vfEnabled' => null, 'vfTotal' => null,
    ];
}

function scaledAttribute(string $path, int $divisor): ?float
{
    $value = metric(readAttribute($path));
    return $value === null ? null : round($value / $divisor, 2);
}

function pciInventory(string $sys, string $udev): array
{
    $cards = [];
    $parents = [];
    $vendors = ['0x10de' => 'NVIDIA', '0x1002' => 'AMD', '0x8086' => 'Intel'];
    foreach (glob("$sys/bus/pci/devices/*:*") ?: [] as $device) {
        $class = substr(readAttribute("$device/class") ?? '', 0, 4);
        if (!in_array($class, ['0x03', '0x12'], true) || is_link("$device/physfn")) {
            continue;
        }
        $pci = pciAddress(basename($device));
        $vendorId = readAttribute("$device/vendor") ?? '';
        if ($pci === null || ($class === '0x12' && $vendorId !== '0x10de')) {
            continue;
        }
        $vendor = $vendors[$vendorId] ?? 'PCI GPU';
        $deviceId = readAttribute("$device/device");
        $record = @file_get_contents("$udev/+pci:$pci");
        $model = $record && preg_match('/^E:ID_MODEL_FROM_DATABASE=(.+)$/m', $record, $match) ? trim($match[1]) : null;
        $card = newCard($pci, $vendor, readAttribute("$device/product_name") ?? $model
            ?? ($deviceId ? $vendor . ' [' . substr($vendorId, 2) . ':' . substr($deviceId, 2) . ']' : $vendor));
        $card['driver'] = linkName("$device/driver");
        $card['gpu'] = metric(readAttribute("$device/gpu_busy_percent"));
        $card['memUsed'] = scaledAttribute("$device/mem_info_vram_used", 1048576);
        $card['memTotal'] = scaledAttribute("$device/mem_info_vram_total", 1048576);
        foreach (glob("$device/hwmon/hwmon*") ?: [] as $sensor) {
            $card['temperature'] ??= scaledAttribute("$sensor/temp1_input", 1000);
            $card['power'] ??= scaledAttribute("$sensor/power1_average", 1000000)
                ?? scaledAttribute("$sensor/power1_input", 1000000);
        }
        $card['vfTotal'] = metric(readAttribute("$device/sriov_totalvfs"));
        $card['vfEnabled'] = metric(readAttribute("$device/sriov_numvfs"));

        $providers = [$pci => $device];
        foreach (glob("$device/virtfn*") ?: [] as $link) {
            $vf = pciAddress(linkName($link) ?? '');
            if ($vf !== null) {
                $providers[$vf] = $link;
                $card['vfs'][] = [
                    'index' => (int) substr(basename($link), 6), 'pci' => $vf, 'driver' => linkName("$link/driver"),
                ];
            }
        }
        foreach ($providers as $parent => $path) {
            $parents[$parent] = $pci;
            foreach (glob("$path/mdev_supported_types/*", GLOB_ONLYDIR) ?: [] as $type) {
                $card['profiles'][] = [
                    'parent' => $parent, 'type' => basename($type), 'name' => readAttribute("$type/name"),
                    'available' => metric(readAttribute("$type/available_instances")),
                ];
            }
        }
        $cards[$pci] = $card;
    }

    foreach (glob("$sys/bus/mdev/devices/*") ?: [] as $device) {
        $path = realpath($device);
        $parent = $path === false ? '' : basename(dirname($path));
        if (isset($parents[$parent])) {
            $cards[$parents[$parent]]['mdevs'][] = [
                'uuid' => basename($device), 'parent' => $parent, 'type' => linkName("$device/mdev_type"),
                'name' => readAttribute("$device/mdev_type/name"),
            ];
        }
    }
    return $cards;
}

function libvirtPciAddress(?\SimpleXMLElement $address): ?string
{
    $parts = [];
    foreach (['domain', 'bus', 'slot', 'function'] as $key) {
        $value = (string) ($address[$key] ?? '');
        if (!preg_match('/^0x[0-9a-f]{1,4}$/iD', $value)) {
            return null;
        }
        $parts[] = hexdec(substr($value, 2));
    }
    return pciAddress(sprintf('%04x:%02x:%02x.%x', ...$parts));
}

function addVmNames(array &$cards, string $runtime): void
{
    if (!function_exists('simplexml_load_file')) {
        return;
    }
    $domains = $devices = $pciGuests = [];
    foreach (glob("$runtime/*.xml") ?: [] as $path) {
        $xml = @simplexml_load_file($path, 'SimpleXMLElement', LIBXML_NONET);
        if ($xml === false) {
            continue;
        }
        $domain = $xml->getName() === 'domain' ? $xml : $xml->domain;
        $name = reportedText((string) $domain->name);
        if ($name === null) {
            continue;
        }
        $domains[strtolower((string) $domain->uuid)] = $name;
        foreach ($domain->devices->hostdev ?? [] as $hostdev) {
            $address = $hostdev->source->address ?? null;
            if ((string) $hostdev['type'] === 'mdev' && isset($address['uuid'])) {
                $devices[strtolower((string) $address['uuid'])] = $name;
            } elseif ((string) $hostdev['type'] === 'pci' && ($pci = libvirtPciAddress($address)) !== null) {
                $pciGuests[$pci] = $name;
            }
        }
    }
    unset($domains[''], $devices['']);
    foreach ($cards as &$card) {
        foreach ($card['mdevs'] as &$mdev) {
            $mdev['vmName'] = $devices[strtolower($mdev['uuid'])] ?? null;
        }
        unset($mdev);
        foreach ($card['vfs'] as &$vf) {
            $vf['vmName'] = $pciGuests[$vf['pci']] ?? null;
        }
        unset($vf);
        if ($card['vgpu'] !== null) {
            foreach ($card['vgpu']['instances'] as &$instance) {
                $instance['vmName'] ??= $domains[strtolower($instance['vmId'] ?? '')]
                    ?? $devices[strtolower($instance['uuid'] ?? '')] ?? null;
            }
            unset($instance);
        }
    }
}

function collectStatus(string $sys = '/sys', ?callable $query = null, string $runtime = '/run'): array
{
    $query ??= __NAMESPACE__ . '\\runSmi';
    $cards = pciInventory($sys, "$runtime/udev/data");
    $warnings = [];
    if (!is_readable("$sys/bus/pci/devices")) {
        $warnings[] = 'pci-unavailable';
    }
    [$code, $output] = $query(['--query-gpu=' . GPU_FIELDS, '--format=csv,noheader,nounits']);
    $readings = $code === 0 ? parseGpuCsv($output) : [];
    foreach ($readings as $pci => $reading) {
        $cards[$pci] = array_replace($cards[$pci] ?? newCard($pci, 'NVIDIA'),
            array_filter($reading, static function ($value) { return $value !== null; }));
    }
    $hasNvidia = in_array('NVIDIA', array_column($cards, 'vendor'), true);
    if (($hasNvidia || !$cards) && !$readings) {
        $warnings[] = $code === 127 ? 'smi-missing' : 'smi-unavailable';
    }
    if (($hasNvidia || !$cards) && !in_array($code, [126, 127], true)) {
        [$vgpuCode, $output] = $query(['vgpu', '-q']);
        $reports = $vgpuCode === 0 ? parseVgpuReport($output) : [];
        foreach ($reports as $pci => $report) {
            $cards[$pci] ??= newCard($pci, 'NVIDIA');
            $cards[$pci]['vgpu'] = $report;
        }
        if (!$reports) {
            $warnings[] = 'vgpu-unavailable';
        }
    }
    foreach ($cards as $card) {
        if ($card['mdevs'] || $card['vfs'] || !empty($card['vgpu']['instances'])) {
            addVmNames($cards, "$runtime/libvirt/qemu");
            break;
        }
    }
    ksort($cards);
    return ['collectedAt' => gmdate('c'), 'gpus' => array_values($cards), 'warnings' => $warnings];
}
