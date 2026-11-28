from hashlib import md5, sha256
from pathlib import Path
from xml.sax.saxutils import quoteattr


ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / 'plugin'
OUTPUT = ROOT / 'dist' / 'vgpu-status.plg'
TARGET = '/usr/local/emhttp/plugins/vgpu-status'
VERSION = '2026.11.29.3'
AUTHOR = 'hellomrli'
REPOSITORY = f'https://github.com/{AUTHOR}/unraid-vgpu-status'


def cdata(text):
    return '<![CDATA[' + text.replace(']]>', ']]]]><![CDATA[>') + ']]>'


def build():
    parts = [
        '<?xml version="1.0" encoding="UTF-8"?>',
        f'<PLUGIN name="vgpu-status" author="{AUTHOR}" version="{VERSION}" min="6.12.0" '
        f'icon="icon-hardware" launch="Tools/VgpuOverview" support="{REPOSITORY}/issues" '
        f'pluginURL="{REPOSITORY}/releases/latest/download/{OUTPUT.name}">',
        f'<CHANGES>\n### {VERSION}\n- Dashboard 改为分卡仪表：突出主要读数，双列短条显示指标，窄屏自动切换单列。\n'
        '- 扩充 Intel GPU TOP 与可选 XPU-SMI、Radeon TOP 采样；缺读数时按卡提示如何核对。\n'
        '- vGPU / VF 的实时占用和配额分栏标注；增加驱动报告的实例编码会话、帧率和帧率上限。\n</CHANGES>',
        '<FILE Run="/bin/sh"><INLINE>' + cdata(
            f'set -eu\ninstall -d -m 0755 {TARGET} {TARGET}/lib\ninstall -d -m 0700 /run/vgpu-status\n'
        ) + '</INLINE></FILE>',
    ]
    for source in sorted(SOURCE.rglob('*')):
        if not source.is_file():
            continue
        name = quoteattr(f'{TARGET}/{source.relative_to(SOURCE).as_posix()}')
        text = source.read_text(encoding='utf-8').strip() + '\n'
        data = text.encode('utf-8')
        parts.append(f'<FILE Name={name} Mode="0644">\n<SHA256>{sha256(data).hexdigest()}</SHA256>\n'
                     f'<MD5>{md5(data).hexdigest()}</MD5>\n<INLINE>{cdata(text)}</INLINE>\n</FILE>')
    parts += [
        '<FILE Method="remove" Run="/bin/sh"><INLINE>'
        + cdata(f'rm -rf -- {TARGET} /run/vgpu-status\n') + '</INLINE></FILE>',
        '</PLUGIN>',
    ]
    OUTPUT.parent.mkdir(parents=True, exist_ok=True)
    OUTPUT.write_bytes(('\n'.join(parts) + '\n').encode('utf-8'))
    print(OUTPUT.relative_to(ROOT))


if __name__ == '__main__':
    build()
