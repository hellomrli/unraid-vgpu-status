from hashlib import md5, sha256
from pathlib import Path
from xml.sax.saxutils import quoteattr


ROOT = Path(__file__).resolve().parents[1]
SOURCE = ROOT / 'plugin'
OUTPUT = ROOT / 'dist' / 'vgpu-status.plg'
TARGET = '/usr/local/emhttp/plugins/vgpu-status'
VERSION = '2026.11.29.2'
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
        f'<CHANGES>\n### {VERSION}\n- 按宿主驱动和实际读数生成面板，跳过未绑定或整卡直通的设备。\n'
        '- 增加 Intel 引擎和频率、AMD 频率和风扇等指标；仅在对应 NVIDIA 卡实际报告时显示 vGPU。\n'
        '- 整卡总览下逐实例显示实时占用与分配配额，支持 NVIDIA vGPU、mdev 与 SR-IOV VF。\n</CHANGES>',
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
