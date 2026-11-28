(() => {
    'use strict';

    const unavailable = '—';
    const messages = {
        'pci-unavailable': '无法读取宿主机 PCI 设备列表。',
        'smi-missing': '未找到 nvidia-smi。NVIDIA 运行指标需要宿主机驱动。',
        'smi-unavailable': 'nvidia-smi 未返回物理卡指标，请检查宿主机驱动或 PCI 直通绑定。',
        'vgpu-unavailable': '未取得 NVIDIA vGPU 报告。普通驱动、直通或不支持 vGPU 的卡可能没有此报告。',
    };

    function element(tag, className, text) {
        const result = document.createElement(tag);
        if (className) result.className = className;
        if (text != null) result.textContent = text;
        return result;
    }

    function number(value, suffix = '') {
        return Number.isFinite(value) ? `${value}${suffix}` : unavailable;
    }

    function memory(source) {
        return source.memUsed == null && source.memTotal == null ? unavailable
            : `${number(source.memUsed)} / ${number(source.memTotal)} MiB`;
    }

    function fieldList(fields) {
        const list = element('dl', 'vgs-fields');
        for (const [label, value] of fields) {
            const field = element('div');
            field.append(element('dt', '', label), element('dd', '', value ?? unavailable));
            list.append(field);
        }
        return list;
    }

    function gauge(label, value, percent) {
        const box = element('div', 'vgs-gauge');
        const line = element('div', 'vgs-between');
        line.append(element('span', 'vgs-muted', label), element('strong', '', value));
        box.append(line);
        if (Number.isFinite(percent)) {
            const bar = element('progress');
            bar.max = 100;
            bar.value = Math.max(0, Math.min(100, percent));
            bar.setAttribute('aria-label', label);
            box.append(bar);
        }
        return box;
    }

    function instanceTitle(instance) {
        return instance.vmName ?? instance.vmId ?? `vGPU ${instance.id ?? unavailable}`;
    }

    function instanceDetail(instance) {
        const box = element('div', 'vgs-instance');
        const heading = element('div', 'vgs-between');
        heading.append(element('strong', '', instanceTitle(instance)), element('span', 'vgs-badge', instance.profile ?? '配置未报告'));
        box.append(heading, fieldList([
            ['帧缓冲（已用 / 分配）', memory(instance)], ['GPU 利用率', number(instance.gpu, '%')],
            ['显存带宽利用率', number(instance.memory, '%')], ['编码 / 解码', `${number(instance.encoder, '%')} / ${number(instance.decoder, '%')}`],
            ['客户机驱动', instance.guestDriver], ['授权状态', instance.license], ['VM ID', instance.vmId],
            ['vGPU ID / 类型 ID', `${instance.id ?? unavailable} / ${instance.typeId ?? unavailable}`], ['vGPU UUID', instance.uuid],
        ]));
        return box;
    }

    function disclosure(key, title, headers, rows, openKeys) {
        const block = element('details', 'vgs-disclosure');
        block.dataset.vgsKey = key;
        block.open = openKeys.has(key);
        const scroller = element('div', 'vgs-scroll');
        const table = element('table');
        const heading = table.createTHead().insertRow();
        for (const title of headers) {
            const cell = element('th', '', title);
            cell.scope = 'col';
            heading.append(cell);
        }
        const body = table.createTBody();
        for (const values of rows) {
            const row = body.insertRow();
            for (const value of values) row.insertCell().textContent = value ?? unavailable;
        }
        scroller.append(table);
        block.append(element('summary', '', title), scroller);
        return block;
    }

    function gpuCard(card, detailed, openKeys) {
        const box = element('section', 'vgs-card');
        const heading = element('div', 'vgs-between');
        heading.append(element('strong', 'vgs-name', card.name));
        const report = card.vgpu;
        const instances = report?.instances ?? [];
        if (report || card.vendor === 'NVIDIA') {
            heading.append(element('span', 'vgs-badge', `活跃 vGPU：${number(report?.active)}`));
        }
        if (card.mdevs.length || card.profiles.length) {
            heading.append(element('span', 'vgs-badge', `已创建 mdev：${card.mdevs.length}`));
        }
        const info = [card.vendor, card.pci, card.driver, card.driverVersion].filter(Boolean);
        if (card.vfTotal > 0) info.push(`SR-IOV VF：${number(card.vfEnabled)} / ${card.vfTotal}`);
        box.append(heading, element('div', 'vgs-meta', info.join(' · ')));
        const gauges = element('div', 'vgs-gauges');
        gauges.append(gauge('GPU', number(card.gpu, '%'), card.gpu), gauge('显存', memory(card),
            card.memTotal > 0 && card.memUsed != null ? 100 * card.memUsed / card.memTotal : null));
        box.append(gauges, element('div', 'vgs-meta', `温度 ${number(card.temperature, ' °C')}　·　功耗 ${number(card.power, ' W')}`));

        if (detailed && instances.length) box.append(element('h3', '', 'vGPU 实例'));
        for (const instance of detailed ? instances : instances.slice(0, 3)) {
            if (detailed) {
                box.append(instanceDetail(instance));
            } else {
                const line = element('div', 'vgs-summary');
                line.append(element('strong', '', instanceTitle(instance)), element('span', '', instance.profile ?? '配置未报告'),
                    element('span', 'vgs-muted', `GPU ${number(instance.gpu, '%')}`));
                box.append(line);
            }
        }
        if (!detailed && instances.length > 3) box.append(element('div', 'vgs-meta', `还有 ${instances.length - 3} 个实例，见完整详情。`));
        if (!detailed && !instances.length) {
            const assigned = card.vfs.filter(vf => vf.vmName);
            const summaries = card.mdevs.map(device => [device.vmName ?? device.uuid, `mdev · ${device.name ?? device.type ?? unavailable}`])
                .concat(assigned.map(vf => [vf.vmName, `VF ${vf.index} · ${vf.pci}`]));
            for (const [name, device] of summaries.slice(0, 3)) {
                const line = element('div', 'vgs-summary');
                line.append(element('strong', '', name), element('span', '', device));
                box.append(line);
            }
        }
        if (report?.active === 0 && !instances.length) {
            box.append(element('div', 'vgs-note', '当前没有活跃的 NVIDIA vGPU。'));
        } else if (report && report.active !== instances.length) {
            box.append(element('div', 'vgs-note', `驱动返回 ${instances.length} 条实例明细，活跃数以驱动报告为准。`));
        } else if (!report && card.vendor === 'NVIDIA') {
            box.append(element('div', 'vgs-note', '驱动未报告此卡的 vGPU 状态。'));
        }
        if (detailed && card.mdevs.length) {
            box.append(disclosure(`${card.pci}/mdevs`, `已创建的 mdev（${card.mdevs.length}）`,
                ['实例 UUID', '配置 / 类型', '父 PCI', '关联虚拟机'],
                card.mdevs.map(device => [device.uuid, device.name ?? device.type, device.parent, device.vmName]), openKeys));
        }
        if (detailed && card.vfs.length) {
            box.append(disclosure(`${card.pci}/vfs`, `SR-IOV 虚拟功能（${card.vfs.length}）`,
                ['VF 编号', 'PCI 地址', '宿主驱动', 'PCI 直通虚拟机'],
                card.vfs.map(vf => [vf.index, vf.pci, vf.driver, vf.vmName]), openKeys));
        }
        if (detailed && card.profiles.length) {
            box.append(disclosure(`${card.pci}/profiles`, `可用配置类型（${card.profiles.length} 条，剩余数不可相加）`,
                ['配置名称', '类型 ID', '父 PCI', '当前可创建'],
                card.profiles.map(profile => [profile.name, profile.type, profile.parent, profile.available]), openKeys));
        }
        return box;
    }

    function mount(root) {
        if (root.dataset.vgsReady) return;
        root.dataset.vgsReady = 'true';
        const detailed = root.dataset.vgsView === 'detail';
        const toolbar = element('div', 'vgs-toolbar');
        const status = element('span', 'vgs-muted', '正在读取 GPU 状态…');
        status.setAttribute('role', 'status');
        const refresh = element('button', 'vgs-refresh', '刷新');
        refresh.type = 'button';
        toolbar.append(status, refresh);
        const body = element('div', 'vgs-body');
        root.replaceChildren(toolbar, body);
        if (!detailed) {
            const link = element('a', 'vgs-more', '查看完整 vGPU 详情 →');
            link.href = '/Tools/VgpuOverview';
            root.append(link);
        }

        let timer;
        let busy = false;
        let lastTime = '';
        async function update() {
            clearTimeout(timer);
            if (busy || document.hidden || !root.isConnected) return;
            busy = refresh.disabled = true;
            const controller = new AbortController();
            const deadline = setTimeout(() => controller.abort(), 15000);
            try {
                const response = await fetch('/plugins/vgpu-status/status.php', {cache: 'no-store', signal: controller.signal});
                if (!response.ok) throw new Error('status');
                const snapshot = await response.json();
                const content = document.createDocumentFragment();
                const openKeys = new Set(Array.from(body.querySelectorAll('details[open]'), item => item.dataset.vgsKey));
                for (const card of snapshot.gpus) content.append(gpuCard(card, detailed, openKeys));
                if (!snapshot.gpus.length) content.append(element('p', 'vgs-note', '未检测到宿主机可见的物理 GPU。'));
                for (const warning of snapshot.warnings) {
                    if (messages[warning]) content.append(element('p', 'vgs-warning', messages[warning]));
                }
                body.replaceChildren(content);
                lastTime = new Date(snapshot.collectedAt).toLocaleTimeString();
                status.textContent = `${snapshot.gpus.length} 张物理卡 · ${lastTime} 更新`;
            } catch {
                status.textContent = lastTime ? `刷新失败，保留 ${lastTime} 的数据` : '读取失败，请检查 WebGUI 连接后重试。';
            } finally {
                clearTimeout(deadline);
                busy = refresh.disabled = false;
                if (!document.hidden && root.isConnected) timer = setTimeout(update, 10000);
            }
        }
        refresh.addEventListener('click', update);
        document.addEventListener('visibilitychange', () => document.hidden ? clearTimeout(timer) : update());
        update();
    }

    const start = () => document.querySelectorAll('[data-vgs-view]').forEach(mount);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start, {once: true});
    else start();
})();
