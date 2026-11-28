(() => {
    'use strict';

    const unavailable = '—';
    const messages = {
        'pci-unavailable': '无法读取宿主机 PCI 设备列表。',
        'smi-missing': '未找到 nvidia-smi。NVIDIA 运行指标需要宿主机驱动。',
        'smi-unavailable': '宿主机已绑定 NVIDIA 驱动，但 nvidia-smi 未返回物理卡指标。',
    };

    function element(tag, className, text) {
        const result = document.createElement(tag);
        if (className) result.className = className;
        if (text != null) result.textContent = text;
        return result;
    }

    function number(value, suffix = '') {
        return Number.isFinite(value) ? `${value}${suffix}` : null;
    }

    function memory(source) {
        if (source.memUsed != null && source.memTotal != null) return `${source.memUsed} / ${source.memTotal} MiB`;
        if (source.memUsed != null) return `已用 ${source.memUsed} MiB`;
        return source.memTotal != null ? `共 ${source.memTotal} MiB` : null;
    }

    function appendFields(box, fields, compact = false) {
        fields = fields.filter(([, value]) => value != null && value !== '');
        if (!fields.length) return;
        if (compact) {
            box.append(element('div', 'vgs-meta', fields.map(([label, value]) => `${label} ${value}`).join(' · ')));
            return;
        }
        const list = element('dl', 'vgs-fields');
        for (const [label, value] of fields) {
            const field = element('div');
            field.append(element('dt', '', label), element('dd', '', value));
            list.append(field);
        }
        box.append(list);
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

    function liveFields(source) {
        return [
            ['GPU 利用率', number(source.gpu, '%')], ['已用显存', number(source.memUsed, ' MiB')],
            ['显存带宽利用率', number(source.memory, '%')], ['编码', number(source.encoder, '%')], ['解码', number(source.decoder, '%')],
            ['引擎平均负载', number(source.engineAverage, '%')], ['计算引擎', number(source.compute, '%')], ['渲染引擎', number(source.render, '%')],
            ['媒体引擎', number(source.media, '%')], ['复制引擎', number(source.copy, '%')], ['显存容量使用率', number(source.memCapacityPct, '%')],
        ].filter(([, value]) => value != null);
    }

    function quotaFields(quotas) {
        const fields = [];
        const labels = [
            ['vramMiB', '显存配额', ' MiB'], ['ggttMiB', 'GGTT 地址空间配额', ' MiB'], ['contexts', '上下文配额', ''],
            ['doorbells', 'Doorbell 配额', ''], ['quantumMs', '调度时间片', ' ms'], ['lowGmMiB', '低区 GM 配额', ' MiB'],
            ['highGmMiB', '高区 GM 配额', ' MiB'], ['fences', 'Fence 配额', ''],
        ];
        for (const [scope, values] of Object.entries(quotas ?? {})) {
            for (const [key, label, unit] of labels) {
                if (Number.isFinite(values[key])) fields.push([`${scope} ${label}`, number(values[key], unit)]);
            }
        }
        return fields;
    }

    function resourceRow({title, identity, profile, source, capacityLabel = '显存容量', quotas, metadata}, detailed) {
        const box = element('article', 'vgs-instance');
        const heading = element('div', 'vgs-between');
        heading.append(element('strong', '', title));
        if (profile) heading.append(element('span', 'vgs-badge', profile));
        box.append(heading);
        if (identity && identity !== title) box.append(element('div', 'vgs-meta', identity));
        const live = liveFields(source);
        if (live.length) {
            box.append(element('div', 'vgs-caption', '实时占用'));
            appendFields(box, live, !detailed);
        } else {
            box.append(element('div', 'vgs-note', '宿主驱动未报告此实例的实时占用。'));
        }
        const allocation = quotaFields(quotas);
        if (source.memTotal != null) allocation.unshift([capacityLabel, number(source.memTotal, ' MiB')]);
        if (allocation.length) {
            box.append(element('div', 'vgs-caption', '分配与容量'));
            appendFields(box, allocation, !detailed);
        }
        if (detailed) appendFields(box, metadata);
        return box;
    }

    function virtualResources(box, card, detailed, openKeys) {
        const instances = card.vgpu?.instances ?? [];
        const mdevByUuid = new Map(card.mdevs.map(device => [device.uuid.toLowerCase(), device]));
        if (instances.length) box.append(element('h3', '', `vGPU 实例资源（${instances.length}）`));
        for (const instance of instances) {
            const uuid = (instance.mdevUuid ?? instance.uuid ?? '').toLowerCase();
            const mdev = mdevByUuid.get(uuid);
            mdevByUuid.delete(uuid);
            const identity = instance.id != null ? `vGPU ${instance.id}` : instance.uuid;
            box.append(resourceRow({
                title: instance.vmName ?? mdev?.vmName ?? instance.vmId ?? identity ?? 'vGPU 实例', identity,
                profile: instance.profile ?? mdev?.name, source: instance, capacityLabel: '分配显存', quotas: instance.memTotal == null ? mdev?.quotas : null,
                metadata: [['客户机驱动', instance.guestDriver], ['授权状态', instance.license], ['VM ID', instance.vmId],
                    ['类型 ID', instance.typeId], ['vGPU UUID', instance.uuid], ['mdev UUID', mdev?.uuid ?? instance.mdevUuid], ['父 PCI', mdev?.parent]],
            }, detailed));
        }
        if (mdevByUuid.size) box.append(element('h3', '', `mdev 实例资源（${mdevByUuid.size}）`));
        for (const device of mdevByUuid.values()) {
            box.append(resourceRow({
                title: device.vmName ?? device.uuid, identity: `mdev ${device.uuid}`, profile: device.name ?? device.type,
                source: device, quotas: device.quotas, metadata: [['类型 ID', device.type], ['父 PCI', device.parent]],
            }, detailed));
        }
        if (!card.vfs.length) return;
        box.append(element('h3', '', `SR-IOV VF 资源（${card.vfs.length}）`));
        const folded = element('details', 'vgs-disclosure');
        folded.dataset.vgsKey = `${card.pci}/other-vfs`;
        folded.open = openKeys.has(folded.dataset.vgsKey);
        let foldedCount = 0;
        for (const vf of card.vfs) {
            const identity = `VF ${vf.index} · ${vf.pci}`;
            const row = resourceRow({
                title: vf.vmName ?? identity, identity, profile: vf.driver, source: vf, capacityLabel: 'VF 可见显存', quotas: vf.quotas,
                metadata: [['承载的 mdev', card.mdevs.filter(device => device.parent === vf.pci).map(device => device.uuid).join('、')]],
            }, detailed);
            if (!detailed && card.vfs.length > 3 && !vf.vmName && !liveFields(vf).length && vf.memTotal == null && !Object.keys(vf.quotas ?? {}).length) {
                folded.append(row);
                foldedCount++;
            } else {
                box.append(row);
            }
        }
        if (foldedCount) {
            folded.prepend(element('summary', '', `展开其他已启用 VF（${foldedCount} 个未报告关联虚拟机或资源读数）`));
            box.append(folded);
        }
    }

    function physicalMetrics(box, card, detailed) {
        const gauges = element('div', 'vgs-gauges');
        const loads = [['GPU 利用率', card.gpu], ['显存带宽', card.memBusy], ['编码', card.encoder], ['解码', card.decoder],
            ...Object.entries(card.engines ?? {})];
        for (const [label, value] of loads) {
            if (Number.isFinite(value)) gauges.append(gauge(label, number(value, '%'), value));
        }
        const vram = memory(card);
        if (vram) gauges.append(gauge(card.memUsed != null && card.memTotal != null ? '显存（已用 / 总量）' : '显存', vram,
            card.memTotal > 0 && card.memUsed != null ? 100 * card.memUsed / card.memTotal : null));
        if (gauges.childElementCount) box.append(gauges);

        const fields = [
            ['温度', number(card.temperature, ' °C')], ['功耗', number(card.power, ' W')], ['核心频率', number(card.coreClock, ' MHz')],
            ['显存频率', number(card.memClock, ' MHz')], ['风扇', number(card.fanRpm, ' RPM')], ['风扇转速比', number(card.fanPercent, '%')],
            ['RC6 休眠率', number(card.rc6, '%')],
        ];
        for (const [name, clocks] of Object.entries(card.gtClocks ?? {})) {
            fields.push([`${name} 实际频率`, number(clocks.actual, ' MHz')]);
            if (detailed || clocks.actual == null) fields.push([`${name} 请求频率`, number(clocks.requested, ' MHz')]);
            if (detailed || (clocks.actual == null && clocks.requested == null)) {
                fields.push([`${name} 频率下限`, number(clocks.min, ' MHz')], [`${name} 频率上限`, number(clocks.max, ' MHz')]);
            }
        }
        const states = {active: '活动', suspended: '挂起', suspending: '正在挂起', resuming: '正在唤醒'};
        fields.push(['电源状态', states[card.runtimeState]], ['PCIe 链路', card.link]);
        const nodes = card.drmNodes ?? [];
        if (detailed) {
            fields.push(['DRM 节点', nodes.join('、')], ['IOMMU 组', card.iommuGroup], ['PCIe 上限', card.maxLink],
                ['功耗上限', number(card.powerLimit, ' W')]);
        } else {
            fields.push(['渲染节点', nodes.filter(node => node.startsWith('/dev/dri/renderD')).join('、')]);
        }
        if (detailed || !Object.keys(card.engines ?? {}).length) fields.push(['硬件引擎', (card.engineNames ?? []).join('、')]);
        appendFields(box, fields, !detailed);
        if (detailed && card.driver === 'i915' && !Object.keys(card.engines ?? {}).length) {
            const device = nodes.find(node => node.startsWith('/dev/dri/card'));
            if (device) box.append(element('p', 'vgs-note', `此卡没有返回引擎利用率。可在宿主机运行 intel_gpu_top -d drm:${device} 检查性能计数器是否可用。`));
        }
    }

    function disclosure(key, title, headers, rows, openKeys) {
        const block = element('details', 'vgs-disclosure');
        block.dataset.vgsKey = key;
        block.open = openKeys.has(key);
        const scroller = element('div', 'vgs-scroll');
        const table = element('table');
        const heading = table.createTHead().insertRow();
        const columns = [...headers.keys()].filter(index => rows.some(row => row[index] != null && row[index] !== ''));
        for (const index of columns) {
            const cell = element('th', '', headers[index]);
            cell.scope = 'col';
            heading.append(cell);
        }
        const body = table.createTBody();
        for (const values of rows) {
            const row = body.insertRow();
            for (const index of columns) row.insertCell().textContent = values[index] ?? unavailable;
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
        if (report?.active != null) {
            heading.append(element('span', 'vgs-badge', `活跃 vGPU：${report.active}`));
        }
        if (card.mdevs.length || card.profiles.length) {
            heading.append(element('span', 'vgs-badge', `已创建 mdev：${card.mdevs.length}`));
        }
        const info = [card.vendor, card.pci, card.driver, card.driverVersion].filter(Boolean);
        if (card.vfTotal > 0) info.push(card.vfEnabled != null ? `SR-IOV VF：${card.vfEnabled} / ${card.vfTotal}` : `支持 ${card.vfTotal} 个 VF`);
        box.append(heading, element('div', 'vgs-meta', info.join(' · ')));
        const total = element('section', 'vgs-total');
        total.append(element('h3', '', '物理 GPU 总览'));
        physicalMetrics(total, card, detailed);
        box.append(total);
        virtualResources(box, card, detailed, openKeys);
        if (report?.active != null && report.active !== instances.length) {
            box.append(element('div', 'vgs-note', `驱动返回 ${instances.length} 条实例明细，活跃数以驱动报告为准。`));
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
            const link = element('a', 'vgs-more', '查看显卡详情 →');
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
                if (!snapshot.gpus.length) content.append(element('p', 'vgs-note', '未检测到由宿主机驱动接管的显卡。未绑定驱动或整卡直通的设备不会显示。'));
                for (const warning of snapshot.warnings) {
                    if (messages[warning]) content.append(element('p', 'vgs-warning', messages[warning]));
                }
                body.replaceChildren(content);
                lastTime = new Date(snapshot.collectedAt).toLocaleTimeString();
                status.textContent = `${snapshot.gpus.length} 张宿主机显卡 · ${lastTime} 更新`;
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
