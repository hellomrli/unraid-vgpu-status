from base64 import encodebytes
from hashlib import md5, sha256
from os import environ
from pathlib import Path
from shutil import which
from subprocess import check_output, run
from tempfile import TemporaryDirectory
from xml.sax.saxutils import quoteattr


ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / 'plugin'
OUTPUT = ROOT / 'dist' / 'vgpu-status.plg'
TARGET = '/usr/local/emhttp/plugins/vgpu-status'
HELPERS = '/usr/local/libexec/vgpu-status'
VERSION = '2026.11.29.4'
AUTHOR = 'hellomrli'
REPOSITORY = f'https://github.com/{AUTHOR}/unraid-vgpu-status'


def cdata(text):
    return '<![CDATA[' + text.replace(']]>', ']]]]><![CDATA[>') + ']]>'


def file_entry(name, data, executable=False):
    mode = 'Mode="0755" Type="base64"' if executable else 'Mode="0644"'
    text = encodebytes(data).decode('ascii') if executable else data.decode('utf-8')
    return (f'<FILE Name={quoteattr(name)} {mode}>\n<SHA256>{sha256(data).hexdigest()}</SHA256>\n'
            f'<MD5>{md5(data).hexdigest()}</MD5>\n<INLINE>{cdata(text)}</INLINE>\n</FILE>')


def native_files():
    compiler = which(environ.get('ZIG', 'zig'))
    if not compiler or check_output([compiler, 'version'], text=True).strip() != '0.15.2':
        raise SystemExit('Build requires the official Zig 0.15.2 toolchain (set ZIG or PATH).')
    toolchain = Path(compiler).resolve().parent
    notice = '\n\n'.join((toolchain / name).read_text().strip() for name in ['LICENSE', 'lib/libc/musl/COPYRIGHT']) + '\n'
    with TemporaryDirectory() as temp:
        binary = Path(temp) / 'intel-pmu'
        run([compiler, 'cc', '-target', 'x86_64-linux-musl', '-mcpu=baseline', '-std=c11', '-Os', '-s', '-g0', '-static',
             f'-ffile-prefix-map={ROOT}=.', '-Wl,--build-id=none', '-Wall', '-Wextra', '-Werror',
             'native/intel-pmu.c', '-o', str(binary)], cwd=ROOT, check=True)
        return [file_entry(f'{HELPERS}/intel-pmu', binary.read_bytes(), True), file_entry(f'{HELPERS}/NOTICE', notice.encode())]


def build():
    parts = [
        '<?xml version="1.0" encoding="UTF-8"?>',
        f'<PLUGIN name="vgpu-status" author="{AUTHOR}" version="{VERSION}" min="6.12.0" '
        f'icon="icon-hardware" launch="Tools/VgpuOverview" support="{REPOSITORY}/issues" '
        f'pluginURL="{REPOSITORY}/releases/latest/download/{OUTPUT.name}">',
        f'<CHANGES>\n### {VERSION}\n- Intel 改为内置采集器直接读取 i915 / xe 驱动性能计数器，无需另装采样工具。\n'
        '- 支持按物理卡、引擎及驱动报告的 xe VF 时间片分别显示负载；未提供的计数不会显示为零。\n</CHANGES>',
        '<FILE Run="/bin/sh"><INLINE>' + cdata(
            f'set -eu\ninstall -d -m 0755 {TARGET} {TARGET}/lib {HELPERS}\ninstall -d -m 0700 /run/vgpu-status\n'
        ) + '</INLINE></FILE>',
    ]
    parts.extend(native_files())
    for source in sorted(SOURCE.rglob('*')):
        if not source.is_file():
            continue
        name = f'{TARGET}/{source.relative_to(SOURCE).as_posix()}'
        text = source.read_text(encoding='utf-8').strip() + '\n'
        parts.append(file_entry(name, text.encode('utf-8')))
    parts += [
        '<FILE Method="remove" Run="/bin/sh"><INLINE>'
        + cdata(f'rm -rf -- {TARGET} {HELPERS} /run/vgpu-status\n') + '</INLINE></FILE>',
        '</PLUGIN>',
    ]
    OUTPUT.parent.mkdir(parents=True, exist_ok=True)
    OUTPUT.write_bytes(('\n'.join(parts) + '\n').encode('utf-8'))
    print(OUTPUT.relative_to(ROOT))


if __name__ == '__main__':
    build()
