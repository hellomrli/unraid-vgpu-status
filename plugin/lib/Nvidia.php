<?php
declare(strict_types=1);

namespace VgpuStatus;

const GPU_FIELDS = 'pci.bus_id,name,driver_version,utilization.gpu,memory.used,memory.total,temperature.gpu,power.draw';

function pciAddress(string $value): ?string
{
    return preg_match('/^(?:0000)?([0-9a-f]{4}:[0-9a-f]{2}:[0-9a-f]{2}\.[0-7])$/iD', trim($value), $match)
        ? strtolower($match[1]) : null;
}

function reportedText(?string $value): ?string
{
    $value = trim($value ?? '');
    return in_array(strtolower(trim($value, '[]')), ['', '-', 'n/a', 'unknown', 'not supported', 'not available'], true)
        ? null : $value;
}

function metric(?string $value): ?float
{
    return preg_match('/^(-?\d+(?:\.\d+)?)\s*(?:%|MiB|W|C)?$/iD', trim($value ?? ''), $match)
        ? (float) $match[1] : null;
}

function parseGpuCsv(string $output): array
{
    $cards = [];
    foreach (explode("\n", $output) as $line) {
        $fields = str_getcsv($line, ',', '"', '');
        if (count($fields) !== 8 || !($pci = pciAddress($fields[0]))) {
            continue;
        }
        $cards[$pci] = [
            'name' => reportedText($fields[1]), 'driverVersion' => reportedText($fields[2]),
            'gpu' => metric($fields[3]), 'memUsed' => metric($fields[4]), 'memTotal' => metric($fields[5]),
            'temperature' => metric($fields[6]), 'power' => metric($fields[7]),
        ];
    }
    return $cards;
}

function parseVgpuReport(string $output): array
{
    $identity = [
        'vm id' => 'vmId', 'vm name' => 'vmName', 'vgpu name' => 'profile', 'vgpu type' => 'typeId',
        'vgpu uuid' => 'uuid', 'guest driver version' => 'guestDriver', 'license status' => 'license',
    ];
    $utilization = ['gpu' => 'gpu', 'memory' => 'memory', 'encoder' => 'encoder', 'decoder' => 'decoder'];
    $reports = [];
    $pci = $index = null;
    $section = '';

    foreach (explode("\n", $output) as $line) {
        $line = trim($line);
        if (preg_match('/^GPU\s+(\S+)$/iD', $line, $header)) {
            $pci = pciAddress($header[1]);
            $index = null;
            $section = '';
            continue;
        }
        if ($pci === null || $line === '') {
            continue;
        }
        $pair = explode(':', $line, 2);
        if (count($pair) !== 2) {
            $section = strtolower($line);
            continue;
        }
        $key = strtolower(trim($pair[0]));
        $value = trim($pair[1]);
        if ($key === 'active vgpus' || $key === 'vgpu id') {
            $reports[$pci] ??= ['active' => null, 'instances' => []];
            $section = '';
            if ($key === 'active vgpus') {
                $reports[$pci]['active'] = preg_match('/^\d+$/D', $value) ? (int) $value : null;
                $index = null;
            } else {
                $index = count($reports[$pci]['instances']);
                $reports[$pci]['instances'][] = ['id' => reportedText($value)];
            }
        } elseif ($index !== null) {
            if (isset($identity[$key])) {
                $reports[$pci]['instances'][$index][$identity[$key]] = reportedText($value);
            } elseif ($section === 'utilization' && isset($utilization[$key])) {
                $reports[$pci]['instances'][$index][$utilization[$key]] = metric($value);
            } elseif (in_array($section, ['fb memory usage', 'frame buffer usage', 'framebuffer usage'], true)
                && in_array($key, ['used', 'total'], true)) {
                $reports[$pci]['instances'][$index][$key === 'used' ? 'memUsed' : 'memTotal'] = metric($value);
            }
        }
    }
    return $reports;
}

function runSmi(array $arguments): array
{
    $binary = is_executable('/usr/bin/nvidia-smi') ? '/usr/bin/nvidia-smi' : '/usr/local/bin/nvidia-smi';
    if (!is_executable($binary)) {
        return [127, ''];
    }
    $timeout = is_executable('/usr/bin/timeout') ? '/usr/bin/timeout' : '/bin/timeout';
    if (!is_executable($timeout) || !function_exists('exec')) {
        return [126, ''];
    }
    $command = array_merge([$timeout, '-k', '1s', '4s', $binary], $arguments);
    exec('LC_ALL=C ' . implode(' ', array_map('escapeshellarg', $command)) . ' 2>&1', $lines, $code);
    return [$code, implode("\n", $lines)];
}
