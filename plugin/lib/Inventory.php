<?php
declare(strict_types=1);

namespace VgpuStatus;

require_once __DIR__ . '/Nvidia.php';
require_once __DIR__ . '/Radeon.php';
require_once __DIR__ . '/Telemetry.php';
require_once __DIR__ . '/IntelPmu.php';
require_once __DIR__ . '/VirtualResources.php';

function newCard(string $pci, string $vendor, ?string $name = null): array
{
    return [
        'pci' => $pci, 'vendor' => $vendor, 'name' => $name ?? $vendor, 'driver' => null, 'driverVersion' => null,
        'gpu' => null, 'memUsed' => null, 'memTotal' => null, 'temperature' => null, 'power' => null,
        'drmNodes' => [], 'gtClocks' => [], 'engineNames' => [], 'engines' => [],
        'vgpu' => null, 'mdevs' => [], 'profiles' => [], 'vfs' => [], 'vfEnabled' => null, 'vfTotal' => null,
    ];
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
        $driver = linkName("$device/driver");
        if ($driver === null || preg_match('/(?:^|[-_])vfio(?:$|[-_])/', $driver)
            || in_array($driver, ['pci-stub', 'pciback', 'xen-pciback', 'uio_pci_generic'], true)) {
            continue;
        }
        $vendor = $vendors[$vendorId] ?? 'PCI GPU';
        $deviceId = readAttribute("$device/device");
        $record = @file_get_contents("$udev/+pci:$pci");
        $model = $record && preg_match('/^E:ID_MODEL_FROM_DATABASE=(.+)$/m', $record, $match) ? trim($match[1]) : null;
        $card = newCard($pci, $vendor, readAttribute("$device/product_name") ?? $model
            ?? ($deviceId ? $vendor . ' [' . substr($vendorId, 2) . ':' . substr($deviceId, 2) . ']' : $vendor));
        $card['driver'] = $driver;
        collectSensors($card, $device);
        $card['vfTotal'] = metric(readAttribute("$device/sriov_totalvfs"));
        $card['vfEnabled'] = metric(readAttribute("$device/sriov_numvfs"));

        $providers = [$pci => $device];
        foreach (glob("$device/virtfn*") ?: [] as $link) {
            $vf = pciAddress(linkName($link) ?? '');
            if ($vf !== null) {
                $providers[$vf] = $link;
                $card['vfs'][] = vfResources($device, $card, $link, $vf);
            }
        }
        usort($card['vfs'], static function ($left, $right) { return $left['index'] <=> $right['index']; });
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
                'name' => readAttribute("$device/mdev_type/name"), 'quotas' => mdevQuotas($cards[$parents[$parent]]['vendor'], "$device/mdev_type"),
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
                $instance['vmName'] ??= $domains[strtolower($instance['vmId'] ?? '')] ?? $devices[strtolower($instance['mdevUuid'] ?? '')]
                    ?? $devices[strtolower($instance['uuid'] ?? '')] ?? null;
            }
            unset($instance);
        }
    }
}

function collectStatus(string $sys = '/sys', ?callable $query = null, string $runtime = '/run', ?callable $intel = null, ?callable $radeon = null): array
{
    $cards = pciInventory($sys, "$runtime/udev/data");
    $warnings = [];
    if (!is_readable("$sys/bus/pci/devices")) {
        $warnings[] = 'pci-unavailable';
    }
    $nvidia = [];
    foreach ($cards as $pci => $card) {
        if ($card['vendor'] === 'NVIDIA' && in_array($card['driver'], ['nvidia', 'nvidia-open'], true)) {
            $nvidia[$pci] = true;
        } else {
            $nodes = preg_grep('~^/dev/dri/card\d+$~D', $card['drmNodes']);
            $node = reset($nodes);
            $extra = [];
            if ($card['vendor'] === 'Intel' && in_array($card['driver'], ['i915', 'xe'], true)) {
                $pmu = sampleIntelPmu($card, $cards, $sys, $intel);
                foreach ($card['vfs'] as $index => $vf) {
                    if (isset($pmu['vfEngines'][$vf['pci']])) $cards[$pci]['vfs'][$index]['engines'] = $pmu['vfEngines'][$vf['pci']];
                }
                unset($pmu['vfEngines']);
                $cards[$pci] = array_replace_recursive($cards[$pci], $pmu);
                if (!$cards[$pci]['engines'] || ($card['driver'] === 'xe' && $card['vfs'])) {
                    $extra = sampleXpuPhysical($pci);
                    if (isset($extra['gpu'])) unset($cards[$pci]['sensorNote']);
                }
            } elseif ($card['vendor'] === 'AMD' && in_array($card['driver'], ['amdgpu', 'radeon'], true)) {
                $radeon ??= __NAMESPACE__ . '\\sampleRadeon';
                $extra = $node ? $radeon($node, $pci) : ['sensorNote' => 'drm-missing'];
            }
            foreach ($extra as $key => $value) {
                if ($key === 'engines' || !isset($cards[$pci][$key])) $cards[$pci][$key] = $value;
            }
        }
        sampleIntelVfs($cards[$pci]);
    }
    if ($nvidia) {
        $query ??= static function ($arguments) { return runTool('nvidia-smi', $arguments, '4s', 'TERM', true); };
        $warnings = array_merge($warnings, collectNvidia($cards, $nvidia, $query));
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
