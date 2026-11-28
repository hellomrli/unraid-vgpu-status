<?php
declare(strict_types=1);

namespace VgpuStatus;

require_once __DIR__ . '/System.php';

function pcieLink(string $device, string $prefix): ?string
{
    $speed = readAttribute("$device/{$prefix}_link_speed");
    $width = metric(readAttribute("$device/{$prefix}_link_width"));
    $parts = [];
    if (preg_match('/^(\d+(?:\.\d+)?) GT\/s\b/', $speed ?? '', $match) && (float) $match[1] > 0) {
        $parts[] = $match[1] . ' GT/s';
    }
    if ($width > 0) {
        $parts[] = '×' . (int) $width;
    }
    return $parts ? implode(' ', $parts) : null;
}

function activeDpmClock(string $path): ?float
{
    return preg_match('/^\s*\w+:\s*([\d.]+)\s*MHz\s*\*/im', readAttribute($path) ?? '', $match)
        ? metric($match[1]) : null;
}

function gtClocks(string $path, array $files): array
{
    $clocks = [];
    foreach (array_combine(['actual', 'requested', 'min', 'max'], $files) as $key => $file) {
        $value = metric(readAttribute("$path/$file"));
        if ($value !== null) {
            $clocks[$key] = $value;
        }
    }
    return $clocks;
}

function collectSensors(array &$card, string $device): void
{
    $card['link'] = pcieLink($device, 'current');
    $card['maxLink'] = pcieLink($device, 'max');
    $card['iommuGroup'] = linkName("$device/iommu_group");
    $state = readAttribute("$device/power/runtime_status");
    $card['runtimeState'] = in_array($state, ['active', 'suspended', 'suspending', 'resuming'], true) ? $state : null;
    $card['gpu'] = metric(readAttribute("$device/gpu_busy_percent"));
    $card['memUsed'] = scaledAttribute("$device/mem_info_vram_used", 1048576);
    $card['memTotal'] = scaledAttribute("$device/mem_info_vram_total", 1048576);
    foreach (glob("$device/hwmon/hwmon*") ?: [] as $sensor) {
        $card['temperature'] ??= scaledAttribute("$sensor/temp1_input", 1000);
        $card['power'] ??= scaledAttribute("$sensor/power1_average", 1000000) ?? scaledAttribute("$sensor/power1_input", 1000000);
        $card['powerLimit'] ??= scaledAttribute("$sensor/power1_cap", 1000000);
        $card['fanRpm'] ??= metric(readAttribute("$sensor/fan1_input"));
        if ($card['driver'] === 'amdgpu') {
            $card['coreClock'] ??= scaledAttribute("$sensor/freq1_input", 1000000);
            $card['memClock'] ??= scaledAttribute("$sensor/freq2_input", 1000000);
        }
    }
    if (in_array($card['driver'], ['amdgpu', 'radeon'], true)) {
        $card['memBusy'] = metric(readAttribute("$device/mem_busy_percent"));
        $card['coreClock'] ??= activeDpmClock("$device/pp_dpm_sclk");
        $card['memClock'] ??= activeDpmClock("$device/pp_dpm_mclk");
    }
    foreach (glob("$device/drm/*") ?: [] as $path) {
        $node = basename($path);
        if (!preg_match('/^(?:card|renderD)\d+$/D', $node)) {
            continue;
        }
        $card['drmNodes'][] = "/dev/dri/$node";
        if ($card['driver'] !== 'i915' || strpos($node, 'card') !== 0) {
            continue;
        }
        $card['engineNames'] = array_map('basename', glob("$path/engine/*", GLOB_ONLYDIR) ?: []);
        foreach (glob("$path/gt/gt[0-9]*", GLOB_ONLYDIR) ?: [] as $gt) {
            $clocks = gtClocks($gt, ['rps_act_freq_mhz', 'rps_cur_freq_mhz', 'rps_min_freq_mhz', 'rps_max_freq_mhz']);
            if ($clocks) {
                $card['gtClocks'][strtoupper(basename($gt))] = $clocks;
            }
        }
        if (!$card['gtClocks']) {
            $clocks = gtClocks($path, ['gt_act_freq_mhz', 'gt_cur_freq_mhz', 'gt_min_freq_mhz', 'gt_max_freq_mhz']);
            if ($clocks) {
                $card['gtClocks']['GT'] = $clocks;
            }
        }
    }
    if ($card['driver'] === 'xe') {
        foreach (glob("$device/tile[0-9]*/gt[0-9]*/freq0", GLOB_ONLYDIR) ?: [] as $path) {
            $clocks = gtClocks($path, ['act_freq', 'cur_freq', 'min_freq', 'max_freq']);
            if ($clocks) {
                $card['gtClocks'][basename(dirname($path, 2)) . '/' . basename(dirname($path))] = $clocks;
            }
        }
    }
}

function lastIntelSample(string $output): array
{
    $depth = $count = $start = $lastStart = $lastLength = 0;
    $quoted = false;
    for ($offset = 0, $length = strlen($output); $offset < $length; $offset++) {
        $char = $output[$offset];
        if ($quoted && $char === '\\') {
            $offset++;
        } elseif ($char === '"') {
            $quoted = !$quoted;
        } elseif (!$quoted && $char === '{') {
            if ($depth++ === 0) $start = $offset;
        } elseif (!$quoted && $char === '}' && $depth > 0 && --$depth === 0) {
            $lastStart = $start;
            $lastLength = $offset - $start + 1;
            $count++;
        }
    }
    return $count < 2 ? [] : (json_decode(substr($output, $lastStart, $lastLength), true) ?? []);
}

function intelReadings(string $output): array
{
    $sample = lastIntelSample($output);
    $readings = [];
    foreach ($sample['engines'] ?? [] as $name => $engine) {
        if (is_numeric($engine['busy'] ?? null)) {
            $readings['engines'][$name] = round((float) $engine['busy'], 1);
        }
    }
    foreach (['rc6' => ['rc6', 'value'], 'coreClock' => ['frequency', 'actual'], 'power' => ['power', 'GPU']] as $key => [$group, $field]) {
        if (is_numeric($sample[$group][$field] ?? null)) {
            $readings[$key] = round((float) $sample[$group][$field], 2);
        }
    }
    return $readings;
}

function sampleIntel(string $node): array
{
    [$code, $output] = runTool('intel_gpu_top', ['-J', '-s', '150', '-o', '-', '-d', 'drm:' . $node], '0.65s', 'INT');
    return in_array($code, [0, 124], true) ? intelReadings($output) : [];
}
