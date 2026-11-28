<?php
declare(strict_types=1);

namespace VgpuStatus;

require_once __DIR__ . '/System.php';

const GPU_FIELDS = 'pci.bus_id,name,driver_version,utilization.gpu,memory.used,memory.total,temperature.gpu,power.draw';
const GPU_EXTRA_FIELDS = [
    'memBusy' => 'utilization.memory', 'encoder' => 'utilization.encoder', 'decoder' => 'utilization.decoder',
    'coreClock' => 'clocks.current.graphics', 'memClock' => 'clocks.current.memory', 'fanPercent' => 'fan.speed', 'powerLimit' => 'power.limit',
    'maxCoreClock' => 'clocks.max.graphics', 'maxMemClock' => 'clocks.max.memory',
];

function parseGpuCsv(string $output, array $extraFields): array
{
    $cards = [];
    foreach (explode("\n", $output) as $line) {
        $fields = str_getcsv($line, ',', '"', '');
        if (count($fields) !== 8 + count($extraFields) || !($pci = pciAddress($fields[0]))) {
            continue;
        }
        $cards[$pci] = [
            'name' => reportedText($fields[1]), 'driverVersion' => reportedText($fields[2]),
            'gpu' => metric($fields[3]), 'memUsed' => metric($fields[4]), 'memTotal' => metric($fields[5]),
            'temperature' => metric($fields[6]), 'power' => metric($fields[7]),
        ];
        foreach (array_keys($extraFields) as $index => $key) {
            $cards[$pci][$key] = metric($fields[8 + $index] ?? null);
        }
    }
    return $cards;
}

function parseVgpuReport(string $output): array
{
    $identity = [
        'vm id' => 'vmId', 'vm name' => 'vmName', 'vgpu name' => 'profile', 'vgpu type' => 'typeId',
        'vgpu uuid' => 'uuid', 'mdev uuid' => 'mdevUuid', 'guest driver version' => 'guestDriver', 'license status' => 'license',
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
            } elseif ($section === 'encoder stats' && in_array($key, ['active sessions', 'average fps'], true)) {
                $reports[$pci]['instances'][$index][$key === 'active sessions' ? 'encoderSessions' : 'encoderFps'] = metric($value);
            } elseif ($key === 'frame rate limit' && preg_match('/^(\d+) FPS$/iD', $value, $limit)) {
                $reports[$pci]['instances'][$index]['frameLimit'] = (int) $limit[1];
            } elseif (in_array($section, ['fb memory usage', 'frame buffer usage', 'framebuffer usage'], true)
                && in_array($key, ['used', 'total'], true)) {
                $reports[$pci]['instances'][$index][$key === 'used' ? 'memUsed' : 'memTotal'] = metric($value);
            }
        }
    }
    return $reports;
}

function collectNvidia(array &$cards, array $eligible, callable $query): array
{
    $fetch = static function ($fields) use ($query) {
        return $query(['--query-gpu=' . GPU_FIELDS . ($fields ? ',' . implode(',', $fields) : ''), '--format=csv,noheader,nounits']);
    };
    $unsupported = static function ($code, $output) { return $code === 2 || ($code !== 0 && stripos($output, 'not a valid field') !== false); };
    $extra = GPU_EXTRA_FIELDS;
    [$code, $output] = $fetch($extra);
    if ($unsupported($code, $output)) {
        [$helpCode, $help] = $query(['--help-query-gpu']);
        $supported = $helpCode === 0 ? array_filter($extra, static function ($field) use ($help) { return strpos($help, '"' . $field . '"') !== false; }) : [];
        $extra = $supported === $extra ? [] : $supported;
        [$code, $output] = $fetch($extra);
        if ($extra && $unsupported($code, $output)) {
            $extra = [];
            [$code, $output] = $fetch($extra);
        }
    }
    $readings = $code === 0 ? array_intersect_key(parseGpuCsv($output, $extra), $eligible) : [];
    foreach ($readings as $pci => $reading) {
        $cards[$pci] = array_replace($cards[$pci], array_filter($reading, static function ($value) { return $value !== null; }));
    }
    if (!in_array($code, [124, 126, 127, 137], true)) {
        [$vgpuCode, $output] = $query(['vgpu', '-q']);
        if ($vgpuCode === 0) {
            foreach (array_intersect_key(parseVgpuReport($output), $eligible) as $pci => $report) {
                if ($report['active'] !== null || $report['instances']) {
                    $cards[$pci]['vgpu'] = $report;
                }
            }
        }
    }
    $reason = $code === 127 ? 'smi-missing' : 'smi-unavailable';
    foreach (array_keys(array_diff_key($eligible, $readings)) as $pci) $cards[$pci]['sensorNote'] = $reason;
    return $readings ? [] : [$reason];
}
