<?php
declare(strict_types=1);

namespace VgpuStatus;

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
    return preg_match('/^(-?\d+(?:\.\d+)?)\s*(?:%|MiB|MHz|W|C)?$/iD', trim($value ?? ''), $match)
        ? (float) $match[1] : null;
}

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

function scaledAttribute(string $path, int $divisor): ?float
{
    $value = metric(readAttribute($path));
    return $value === null ? null : round($value / $divisor, 2);
}

function runTool(string $name, array $arguments, string $limit, string $signal = 'TERM', bool $withErrors = false): array
{
    $binary = is_executable("/usr/bin/$name") ? "/usr/bin/$name" : "/usr/local/bin/$name";
    if ($name === 'intel-pmu') $binary = '/usr/local/libexec/vgpu-status/intel-pmu';
    if ($name === 'xpu-smi' && !is_executable($binary)) $binary = '/opt/xpu-smi/bin/xpu-smi';
    if (!is_executable($binary)) {
        return [127, ''];
    }
    $timeout = is_executable('/usr/bin/timeout') ? '/usr/bin/timeout' : '/bin/timeout';
    if (!is_executable($timeout) || !function_exists('exec')) {
        return [126, ''];
    }
    $command = array_merge([$timeout, '-s', $signal, '-k', '0.5s', $limit, $binary], $arguments);
    exec('LC_ALL=C ' . implode(' ', array_map('escapeshellarg', $command)) . ($withErrors ? ' 2>&1' : ' 2>/dev/null'), $lines, $code);
    return [$code, implode("\n", $lines)];
}
