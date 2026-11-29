<?php
declare(strict_types=1);

namespace VgpuStatus;

require_once __DIR__ . '/System.php';

function intelPmuPath(array $card, array $cards, string $sys): ?string
{
    $base = "$sys/bus/event_source/devices/" . $card['driver'];
    $named = $base . '_' . str_replace(':', '_', $card['pci']);
    if (is_dir($named)) return $named;
    if ($card['driver'] !== 'i915' || !is_dir($base)) return null;
    if (is_link("$base/device")) return linkName("$base/device") === $card['pci'] ? $base : null;
    foreach ($cards as $other) {
        if ($other['driver'] === 'i915' && $other['pci'] !== $card['pci'] && !is_dir($base . '_' . str_replace(':', '_', $other['pci']))) return null;
    }
    return $base;
}

function pmuPrefix(string $pmu, string $sys): ?string
{
    $type = readAttribute("$pmu/type");
    $cpus = readAttribute("$pmu/cpumask") ?? readAttribute("$pmu/cpus") ?? readAttribute("$sys/devices/system/cpu/online");
    if (!preg_match('/^[1-9]\d*$/D', $type ?? '') || !preg_match('/^(\d+)(?:[-,]|$)/D', $cpus ?? '', $first)) return null;
    return "$type/{$first[1]}/";
}

function pmuConfig(string $pmu, string $name, string $key): ?string
{
    $alias = readAttribute("$pmu/events/$name");
    if (!preg_match('/^' . $key . '=(?:0x([a-f0-9]{1,16})|(\d{1,9}))$/iD', $alias ?? '', $value)) return null;
    return $value[1] !== '' ? strtolower($value[1]) : dechex((int)$value[2]);
}

function addI915Events(array &$events, string $pmu, string $prefix): void
{
    $classes = ['rcs' => 'Render/3D', 'bcs' => 'Blitter', 'vcs' => 'Video', 'vecs' => 'VideoEnhance', 'ccs' => 'Compute'];
    foreach (glob("$pmu/events/*") ?: [] as $file) {
        $name = basename($file);
        if (preg_match('/^(rcs|bcs|vcs|vecs|ccs)(\d+)-busy$/D', $name, $parts)) {
            $path = ['engines', $classes[$parts[1]] . '/' . $parts[2]];
            $mode = 'busy';
        } elseif (preg_match('/^(rc6-residency|actual-frequency|requested-frequency)(?:-gt(\d+))?$/D', $name, $parts)) {
            $clock = $parts[1] !== 'rc6-residency';
            $actual = $parts[1] === 'actual-frequency';
            if (isset($parts[2])) {
                $gt = 'GT' . $parts[2];
                $path = $clock ? ['gtClocks', $gt, $actual ? 'actual' : 'requested'] : ['gtRc6', $gt];
            } else {
                $path = [$clock ? ($actual ? 'coreClock' : 'requestedClock') : 'rc6'];
            }
            $mode = $clock ? 'rate' : 'busy';
        } elseif ($name === 'interrupts') {
            $path = ['interrupts'];
            $mode = 'rate';
        } else continue;
        $config = pmuConfig($pmu, $name, 'config');
        if ($config !== null) $events[] = [$prefix . $config, $path, $mode, 1];
    }
}

function pmuFormat(string $pmu, array $names): array
{
    $fields = [];
    foreach ($names as $name) {
        if (!preg_match('/^config:(\d+)(?:-(\d+))?$/D', readAttribute("$pmu/format/$name") ?? '', $bits)) continue;
        $start = (int)$bits[1];
        $end = (int)($bits[2] ?? $start);
        if ($start <= $end && $end < 64 && $end - $start < 31) $fields[$name] = [$start, (1 << ($end - $start + 1)) - 1];
    }
    return $fields;
}

function pmuSelector(array $fields, array $values): ?string
{
    $config = 0;
    foreach ($values as $name => $value) {
        if (!isset($fields[$name]) || $value < 0 || $value > $fields[$name][1]) return null;
        $config |= $value << $fields[$name][0];
    }
    return dechex($config);
}

function addPlatformEvents(array &$events, string $sys, string $pci): void
{
    $local = readAttribute("$sys/bus/pci/devices/$pci/local_cpulist");
    if (!preg_match('/^(\d+)(?:[-,]|$)/D', $local ?? '', $cpu)) return;
    $package = static function ($cpu) use ($sys) { return readAttribute("$sys/devices/system/cpu/cpu$cpu/topology/physical_package_id"); };
    $localPackage = $package($cpu[1]);
    foreach ([['power','energy-gpu','Joules','power'], ['uncore_imc','data_reads','MiB','imcRead'], ['uncore_imc','data_writes','MiB','imcWrite']] as [$source,$name,$unit,$key]) {
        $pmu = "$sys/bus/event_source/devices/$source";
        $prefix = pmuPrefix($pmu, $sys);
        if ($localPackage === null || $prefix === null || $localPackage !== $package(explode('/', $prefix)[1])) continue;
        $id = pmuConfig($pmu, $name, 'event');
        $scale = readAttribute("$pmu/events/$name.scale");
        if ($id === null || !is_numeric($scale) || $scale <= 0 || readAttribute("$pmu/events/$name.unit") !== $unit) continue;
        $config = pmuSelector(pmuFormat($pmu, ['event']), ['event' => hexdec($id)]);
        if ($config !== null) $events[] = [$prefix . $config, [$key], 'rate', (float)$scale];
    }
}

function addXeEvents(array &$events, array $card, string $pmu, string $prefix, callable $query): int
{
    $active = pmuConfig($pmu, 'engine-active-ticks', 'event');
    $total = pmuConfig($pmu, 'engine-total-ticks', 'event');
    if ($active === null || $total === null) return 2;
    $nodes = $card['drmNodes'];
    $render = preg_grep('~/renderD\d+$~D', $nodes);
    $node = reset($render) ?: reset($nodes);
    if (!$node) return 2;
    [$code, $output] = $query(['xe-engines', $node]);
    if ($code !== 0) return $code;
    $fields = pmuFormat($pmu, ['gt', 'engine_class', 'engine_instance', 'function', 'event']);
    $classes = ['Render/3D', 'Blitter', 'Video', 'VideoEnhance', 'Compute'];
    $functions = [0 => null];
    $perFunction = $card['vfs'] && isset($fields['function']);
    if ($perFunction) {
        foreach ($card['vfs'] as $vf) $functions[$vf['index'] + 1] = $vf['pci'];
    }
    foreach ($functions as $function => $pci) {
        foreach (explode("\n", trim($output)) as $line) {
            if (!preg_match('/^(\d+) ([0-4]) (\d+)$/D', $line, $engine)) continue;
            $values = ['gt' => (int)$engine[1], 'engine_class' => (int)$engine[2], 'engine_instance' => (int)$engine[3]];
            if ($perFunction) $values['function'] = $function;
            $numerator = pmuSelector($fields, $values + ['event' => hexdec($active)]);
            $denominator = pmuSelector($fields, $values + ['event' => hexdec($total)]);
            if ($numerator === null || $denominator === null) continue;
            $label = 'GT' . $engine[1] . ' ' . $classes[$engine[2]] . '/' . $engine[3];
            $path = $pci === null ? ['engines', ($perFunction ? 'PF ' : '') . $label] : ['vfEngines', $pci, $label];
            $events[] = [$prefix . "$numerator:$denominator", $path, 'ticks', 1];
            if (count($events) >= 2048) return 0;
        }
    }
    return 0;
}

function pmuReadings(array $events, string $output): array
{
    $readings = [];
    foreach (explode("\n", $output) as $line) {
        if (!preg_match('/^(\d+) (\d+) ([1-9]\d*) (\d+)$/D', $line, $sample) || !isset($events[$sample[1]])) continue;
        [, $path, $mode, $scale] = $events[$sample[1]];
        if ($mode === 'ticks' && $sample[4] === '0') continue;
        $denominator = $mode === 'ticks' ? $sample[4] : $sample[3];
        $value = (float)$sample[2] / $denominator * ($mode === 'rate' ? 1e9 : 100) * $scale;
        if (!is_finite($value) || ($mode !== 'rate' && $value > 102)) continue;
        $field = &$readings;
        foreach ($path as $key) $field = &$field[$key];
        $field = round($mode === 'rate' ? $value : min(100, $value), 2);
        unset($field);
    }
    return $readings;
}

function sampleIntelPmu(array $card, array $cards, string $sys, ?callable $query = null): array
{
    $pmu = intelPmuPath($card, $cards, $sys);
    if ($pmu === null || ($prefix = pmuPrefix($pmu, $sys)) === null) return ['sensorNote' => 'intel-no-pmu'];
    $query ??= static function ($args) { return runTool('intel-pmu', $args, '2s'); };
    $events = [];
    $code = 2;
    if ($card['driver'] === 'i915') {
        addI915Events($events, $pmu, $prefix);
        if (basename($pmu) === 'i915') addPlatformEvents($events, $sys, $card['pci']);
    } else {
        $code = addXeEvents($events, $card, $pmu, $prefix, $query);
    }
    $readings = [];
    if ($events) {
        [$code, $output] = $query(array_merge(['sample'], array_column($events, 0)));
        if ($code === 0) $readings = pmuReadings($events, $output);
    }
    if (array_diff_key($readings, array_flip(['power', 'imcRead', 'imcWrite']))) $readings['pmuName'] = basename($pmu);
    if (empty($readings['engines'])) $readings['sensorNote'] = $code === 3 ? 'intel-denied' : 'intel-no-sample';
    return $readings;
}
