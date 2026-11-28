<?php
declare(strict_types=1);

namespace VgpuStatus;

require_once __DIR__ . '/System.php';

function vfQuotas(string $device, array $card, array $vf): array
{
    $slot = 'vf' . ($vf['index'] + 1);
    $locations = [];
    if ($card['driver'] === 'xe') {
        $locations[] = "$device/sriov_admin/$slot";
    } elseif ($card['driver'] === 'i915') {
        foreach ($card['drmNodes'] as $node) {
            if (strpos($node, '/dev/dri/card') !== 0) continue;
            foreach (['iov', 'prelim_iov'] as $tree) {
                $locations[] = "$device/drm/" . basename($node) . "/$tree/$slot";
            }
        }
    }
    $quotas = [];
    foreach ($locations as $location) {
        if (!is_dir($location)) continue;
        $linkedPci = linkName("$location/device");
        if ($linkedPci !== null && pciAddress($linkedPci) !== $vf['pci']) continue;
        $paths = $card['driver'] === 'xe' ? ["$location/profile"] : (glob("$location/gt[0-9]*", GLOB_ONLYDIR) ?: []);
        foreach ($paths as $path) {
            $values = [
                'vramMiB' => scaledAttribute("$path/vram_quota", 1048576),
                'ggttMiB' => scaledAttribute("$path/ggtt_quota", 1048576),
                'contexts' => metric(readAttribute("$path/contexts_quota")),
                'doorbells' => metric(readAttribute("$path/doorbells_quota")),
                'quantumMs' => metric(readAttribute("$path/exec_quantum_ms")),
            ];
            $values = array_filter($values, static function ($value) { return $value !== null; });
            if ($values) $quotas[$card['driver'] === 'xe' ? 'VF' : strtoupper(basename($path))] = $values;
        }
        if ($quotas) break;
    }
    return $quotas;
}

function vfResources(string $device, array $card, string $link, string $pci): array
{
    $vf = ['index' => (int) substr(basename($link), 6), 'pci' => $pci, 'driver' => linkName("$link/driver")];
    $vf['gpu'] = metric(readAttribute("$link/gpu_busy_percent"));
    $vf['memory'] = metric(readAttribute("$link/mem_busy_percent"));
    $vf['memUsed'] = scaledAttribute("$link/mem_info_vram_used", 1048576);
    $vf['memTotal'] = scaledAttribute("$link/mem_info_vram_total", 1048576);
    $vf['quotas'] = vfQuotas($device, $card, $vf);
    return $vf;
}

function sampleIntelVfs(array &$card, ?callable $query = null): void
{
    if (!$card['vfs'] || $card['vendor'] !== 'Intel' || !in_array($card['driver'], ['i915', 'xe'], true)) return;
    $query ??= static function ($args) { return runTool('xpu-smi', $args, '3s'); };
    [$code, $output] = $query(['vgpu', '-d', $card['pci'], '--stats', '-j']);
    if ($code !== 0) return;
    $report = json_decode($output, true);
    if (!is_array($report['vf_list'] ?? null)) return;
    $keys = ['gpu_util' => 'engineAverage', 'ce_util' => 'compute', 're_util' => 'render', 'me_util' => 'media',
        'coe_util' => 'copy', 'mem_util' => 'memCapacityPct'];
    $byPci = array_flip(array_column($card['vfs'], 'pci'));
    foreach ($report['vf_list'] as $reading) {
        $pci = pciAddress((string) ($reading['bdf_address'] ?? ''));
        if ($pci === null || !isset($byPci[$pci])) continue;
        foreach ($keys as $field => $key) {
            $value = $reading[$field] ?? null;
            if (is_numeric($value) && $value >= 0 && $value <= 100) {
                $card['vfs'][$byPci[$pci]][$key] = round((float) $value, 2);
            }
        }
    }
}

function mdevQuotas(string $vendor, string $type): array
{
    $description = readAttribute("$type/description") ?? '';
    $values = [];
    if ($vendor === 'Intel') {
        foreach (['low_gm_size' => 'lowGmMiB', 'high_gm_size' => 'highGmMiB'] as $attribute => $key) {
            if (preg_match("/^$attribute:\\s*(\\d+)\\s*MB\\s*$/mi", $description, $match)) $values[$key] = (int) $match[1];
        }
        if (preg_match('/^fence:\s*(\d+)\s*$/mi', $description, $match)) $values['fences'] = (int) $match[1];
    } elseif ($vendor === 'NVIDIA' && preg_match('/\bframebuffer\s*=\s*(\d+)\s*M(?:i?B)?\b/i', $description, $match)) {
        $values['vramMiB'] = (int) $match[1];
    }
    return $values ? ['mdev' => $values] : [];
}
