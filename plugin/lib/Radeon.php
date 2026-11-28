<?php
declare(strict_types=1);

namespace VgpuStatus;

require_once __DIR__ . '/System.php';

function radeonReadings(string $output, string $pci): array
{
    $bus = substr($pci, 5, 2);
    if (!preg_match('/^\d+\.\d+: bus ([0-9a-f]{2}), (.+)$/im', $output, $row) || strtolower($row[1]) !== $bus) return [];
    $engines = ['ee' => 'Event', 'vgt' => 'Vertex', 'ta' => 'Texture', 'tc' => 'Texture Cache', 'sx' => 'Shader Export',
        'sh' => 'Sequencer', 'spi' => 'Shader Interpolator', 'sc' => 'Scan Converter', 'pa' => 'Primitive Assembly',
        'db' => 'Depth Block', 'cb' => 'Color Block'];
    $loads = ['gpu' => 'gpu', 'uvd' => 'decoder', 'vce0' => 'encoder'];
    $readings = [];
    foreach (explode(',', $row[2]) as $item) {
        if (!preg_match('/^([a-z0-9]+)\s+(\d+(?:\.\d+)?)%(?:\s+(\d+(?:\.\d+)?)(mb|ghz))?$/iD', trim($item), $match)) continue;
        $key = strtolower($match[1]);
        $percent = (float) $match[2];
        if ($percent <= 100 && isset($loads[$key])) $readings[$loads[$key]] = $percent;
        if ($percent <= 100 && isset($engines[$key])) $readings['engines'][$engines[$key]] = $percent;
        if (!isset($match[4])) continue;
        if (in_array($key, ['vram', 'gtt'], true) && strtolower($match[4]) === 'mb') {
            $readings[$key === 'vram' ? 'memUsed' : 'gttUsed'] = (float) $match[3];
        } elseif (in_array($key, ['sclk', 'mclk'], true) && strtolower($match[4]) === 'ghz') {
            $readings[$key === 'sclk' ? 'coreClock' : 'memClock'] = round((float) $match[3] * 1000, 2);
        }
    }
    return $readings;
}

function sampleRadeon(string $node, string $pci): array
{
    [$code, $output] = runTool('radeontop', ['-p', $node, '-d', '-', '-l', '1'], '2.5s');
    $readings = $code === 0 ? radeonReadings($output, $pci) : [];
    return $readings ?: ['sensorNote' => $code === 127 ? 'radeon-missing' : 'radeon-no-sample'];
}
