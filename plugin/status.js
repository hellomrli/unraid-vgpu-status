(() => {
    'use strict';

    const unavailable = '—';
    const digits = new Intl.NumberFormat('zh-CN', {maximumFractionDigits: 2});
    const messages = {
        'pci-unavailable': '无法读取宿主机 PCI 设备列表。',
        'smi-missing': '未找到 nvidia-smi。请检查宿主机的 NVIDIA 驱动工具。',
        'smi-unavailable': 'nvidia-smi 没有返回这张卡的读数。可在宿主机运行 nvidia-smi -L 核对设备。',
        'intel-denied': '当前采集进程无权读取这张卡的驱动性能计数器。',
        'intel-no-pmu': '宿主机没有暴露可明确归属这张卡的 GPU 性能计数器。',
        'intel-no-sample': '驱动未返回有效的引擎计数器样本。',
        'radeon-missing': '未找到 radeontop。可安装 Radeon TOP 补充这张卡的引擎读数。',
        'radeon-no-sample': 'radeontop 未返回此卡的有效引擎样本。',
        'drm-missing': '没有找到这张卡对应的 DRM 节点，无法按卡采样。',
    };

    function element(tag, className, text) {
        const result = document.createElement(tag);
        if (className) result.className = className;
        if (text != null) result.textContent = text;
        return result;
    }

    function number(value, suffix = '') {
        return Number.isFinite(value) ? `${digits.format(value)}${suffix}` : null;
    }

    function ratio(value, capacity) {
        return Number.isFinite(value) && capacity > 0 ? value * 100 / capacity : null;
    }

    function percent(label, value) {
        return [label, number(value, '%'), value];
    }

    function memoryReading(label, used, total) {
        if (!Number.isFinite(used)) return [`${label}容量`, number(total, ' MiB')];
        if (!Number.isFinite(total)) return [`已用${label}`, number(used, ' MiB')];
        const scale = total >= 1024 && (used === 0 || used >= 64) ? 1024 : 1;
        return [`${label} · 已用/总量`, `${number(used / scale)} / ${number(total / scale)} ${scale === 1 ? 'MiB' : 'GiB'}`, ratio(used, total)];
    }

    function appendFields(box, fields, kind = '') {
        const list = element('dl', `vgs-readings ${kind}`);
        for (const [label, value, load] of fields) {
            if (value == null || value === '') continue;
            const field = element('div', 'vgs-reading');
            const reading = element('dd');
            reading.append(element('b', '', value));
            if (Number.isFinite(load)) {
                const bar = element('progress');
                bar.max = 100;
                bar.value = Math.max(0, Math.min(100, load));
                bar.title = `${label} · ${number(load, '%')}`;
                bar.setAttribute('aria-hidden', 'true');
                reading.append(bar);
            }
            field.append(element('dt', '', label), reading);
            list.append(field);
        }
        if (list.childElementCount) box.append(list);
    }

    function liveFields(source) {
        return [
            percent('GPU 利用率', source.gpu), ['已用显存', number(source.memUsed, ' MiB'), ratio(source.memUsed, source.memTotal)],
            percent('显存带宽', source.memory), percent('编码', source.encoder), percent('解码', source.decoder),
            percent('引擎平均负载', source.engineAverage), percent('计算引擎', source.compute), percent('渲染引擎', source.render),
            percent('媒体引擎', source.media), percent('复制引擎', source.copy), percent('显存容量使用率', source.memCapacityPct),
            ['编码会话', number(source.encoderSessions)], ['编码帧率', number(source.encoderFps, ' FPS')],
            ...Object.entries(source.engines ?? {}).map(([name, value]) => percent(`${engineLabel(name)} · VF 时间片`, value)),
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
                if (Number.isFinite(values[key])) fields.push([scope === 'VF' || scope === 'mdev' ? label : `${scope} ${label}`, number(values[key], unit)]);
            }
        }
        return fields;
    }

    function resourceRow({title, identity, profile, source, capacityLabel = '显存容量', quotas, metadata}, detailed) {
        const box = element('article', 'vgs-instance');
        const heading = element('div', 'vgs-instance-head');
        heading.append(element('strong', 'vgs-instance-name', title));
        if (identity && identity !== title) heading.append(element('span', 'vgs-id', identity));
        if (profile) heading.append(element('span', 'vgs-badge', profile));
        box.append(heading);
        const live = liveFields(source);
        if (live.length) {
            box.append(element('div', 'vgs-caption', '实时占用'));
            appendFields(box, live);
        } else {
            box.append(element('div', 'vgs-note', '宿主驱动未报告此实例的实时占用。'));
        }
        const allocation = quotaFields(quotas);
        if (source.memTotal != null) allocation.unshift([capacityLabel, number(source.memTotal, ' MiB')]);
        if (source.frameLimit != null) allocation.push(['帧率上限', number(source.frameLimit, ' FPS')]);
        if (allocation.length) {
            box.append(element('div', 'vgs-caption', '分配与容量'));
            appendFields(box, allocation, 'vgs-allocation');
        }
        if (detailed) appendFields(box, metadata, 'vgs-information');
        return box;
    }

    function groupTitle(label, count) {
        const title = element('h4', 'vgs-group', label);
        title.append(element('span', 'vgs-count', count));
        return title;
    }

    function virtualResources(box, card, detailed, openKeys) {
        const instances = card.vgpu?.instances ?? [];
        const mdevByUuid = new Map(card.mdevs.map(device => [device.uuid.toLowerCase(), device]));
        if (instances.length) box.append(groupTitle('vGPU 实例', instances.length));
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
        if (mdevByUuid.size) box.append(groupTitle('mdev 实例', mdevByUuid.size));
        for (const device of mdevByUuid.values()) {
            box.append(resourceRow({
                title: device.vmName ?? 'mdev', identity: device.uuid, profile: device.name ?? device.type,
                source: device, quotas: device.quotas, metadata: [['类型 ID', device.type], ['父 PCI', device.parent]],
            }, detailed));
        }
        if (!card.vfs.length) return;
        box.append(groupTitle('SR-IOV VF', card.vfs.length));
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

    function engineLabel(name) {
        const scoped = name.match(/^((?:PF )?GT\d+) (.+)$/);
        if (scoped) return `${scoped[1]} ${engineLabel(scoped[2])}`;
        const names = {'Render/3D': '渲染 / 3D', Blitter: '复制引擎', VideoEnhance: '视频增强', Video: '视频引擎', Compute: '计算引擎',
            Event: '事件引擎', Vertex: '顶点引擎', Texture: '纹理引擎', 'Texture Cache': '纹理缓存', Sequencer: '着色器调度',
            'Shader Export': '着色器输出', 'Shader Interpolator': '着色器插值', 'Scan Converter': '扫描转换',
            'Primitive Assembly': '图元装配', 'Depth Block': '深度单元', 'Color Block': '颜色单元'};
        const base = name.replace(/\/\d+$/, '');
        return Object.hasOwn(names, base) ? names[base] + name.slice(base.length).replace('/', ' ') : name;
    }

    function physicalMetrics(box, card, detailed, openKeys) {
        const engines = Object.entries(card.engines ?? {}).filter(([, value]) => Number.isFinite(value));
        const render = engines.findIndex(([name]) => /(?:^| )Render\/3D(?:\/|$)/.test(name));
        if (render > 0 && !Number.isFinite(card.gpu)) engines.unshift(...engines.splice(render, 1));
        const primary = Number.isFinite(card.gpu) ? percent('GPU 利用率', card.gpu)
            : engines.length ? percent(engineLabel(engines[0][0]), engines[0][1]) : [];
        appendFields(box, [primary, ['温度', number(card.temperature, ' °C')], ['功耗', number(card.power, ' W'), ratio(card.power, card.powerLimit)]], 'vgs-headline');
        const fields = [memoryReading('显存', card.memUsed, card.memTotal), percent('显存带宽', card.memBusy),
            ['核心频率', number(card.coreClock, ' MHz'), ratio(card.coreClock, card.maxCoreClock)],
            ['显存频率', number(card.memClock, ' MHz'), ratio(card.memClock, card.maxMemClock)],
            percent('编码', card.encoder), percent('解码', card.decoder),
            ['风扇转速', number(card.fanRpm, ' RPM'), ratio(card.fanRpm, card.fanMaxRpm)], percent('风扇转速比', card.fanPercent),
            ['核心电压', number(card.voltage, ' V')], percent('显存容量使用率', card.memCapacityPct),
            ...engines.slice(Number.isFinite(card.gpu) ? 0 : 1).map(([name, value]) => percent(engineLabel(name), value)),
            memoryReading('GTT', card.gttUsed, card.gttTotal), percent('RC6 休眠率', card.rc6), ['中断', number(card.interrupts, ' 次/s')],
            ...Object.entries(card.gtRc6 ?? {}).map(([gt, value]) => percent(`${gt} RC6 休眠率`, value)),
            ['系统 IMC 读', number(card.imcRead, ' MiB/s')], ['系统 IMC 写', number(card.imcWrite, ' MiB/s')],
            ['请求频率', number(card.requestedClock, ' MHz')], ['功耗上限', number(card.powerLimit, ' W')],
            [card.link ? 'PCIe 链路' : 'PCIe 上限', card.link ?? card.maxLink]];
        const technical = [['PCI 地址', card.pci], ['宿主驱动', [card.driver, card.driverVersion].filter(Boolean).join(' · ')],
            ['DRM 节点', (card.drmNodes ?? []).join('、')], ['IOMMU 组', card.iommuGroup], ['PCIe 上限', card.maxLink],
            ['最高核心频率', number(card.maxCoreClock, ' MHz')], ['最高显存频率', number(card.maxMemClock, ' MHz')],
            ['硬件引擎', (card.engineNames ?? []).join('、')], ['直接采样的 PMU', card.pmuName]];
        for (const [name, clocks] of Object.entries(card.gtClocks ?? {})) {
            fields.push([`${name} 实际频率`, number(clocks.actual, ' MHz'), ratio(clocks.actual, clocks.max)]);
            (detailed || clocks.actual == null ? fields : technical).push([`${name} 请求频率`, number(clocks.requested, ' MHz')]);
            const limits = clocks.actual == null && clocks.requested == null ? fields : technical;
            limits.push([`${name} 频率下限`, number(clocks.min, ' MHz')], [`${name} 频率上限`, number(clocks.max, ' MHz')]);
        }
        if (!engines.length && card.engineNames?.length) fields.push(['硬件引擎', number(card.engineNames.length, ' 个')]);
        appendFields(box, fields);

        const node = card.drmNodes?.find(path => /^\/dev\/dri\/card\d+$/.test(path));
        const hasLoad = [card.gpu, card.encoder, card.decoder, card.memBusy].some(Number.isFinite) || engines.length > 0;
        const note = messages[card.sensorNote] ?? (!hasLoad ? '此卡未报告利用率。设备参数和分配配额不是实时占用。' : null);
        if (note && (!hasLoad || detailed)) box.append(element('p', 'vgs-note', note));
        const info = element('details', 'vgs-disclosure');
        info.dataset.vgsKey = `${card.pci}/device`;
        info.open = openKeys.has(info.dataset.vgsKey);
        info.append(element('summary', '', '设备与采集信息'));
        appendFields(info, technical, 'vgs-information');
        if (note && hasLoad && !detailed) info.append(element('p', 'vgs-note', note));
        if (card.sensorNote && node && ['amdgpu', 'radeon'].includes(card.driver)) {
            info.append(element('div', 'vgs-note', '在宿主机终端核对这张卡：'), element('code', '', `radeontop -p ${node} -d - -l 1`));
        }
        if (card.sensorNote && ['i915', 'xe'].includes(card.driver)) {
            info.append(element('div', 'vgs-note', '宿主机已注册的性能计数设备：'), element('code', '', 'ls /sys/bus/event_source/devices/'));
        }
        box.append(info);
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

    function gpuCard(card, index, detailed, openKeys) {
        const box = element('section', 'vgs-card');
        const heading = element('div', 'vgs-head');
        const glyph = element('span', 'vgs-glyph');
        glyph.setAttribute('aria-hidden', 'true');
        const title = element('div', 'vgs-title');
        const kicker = element('div', 'vgs-kicker');
        kicker.append(element('b', '', `GPU ${String(index + 1).padStart(2, '0')}`), element('span', '', '物理总览'));
        title.append(kicker, element('h3', 'vgs-name', card.name));
        const states = {active: '活动', suspended: '挂起', suspending: '正在挂起', resuming: '正在唤醒'};
        const rail = element('div', 'vgs-rail');
        for (const value of [card.driver, states[card.runtimeState]]) if (value) rail.append(element('span', '', value));
        const report = card.vgpu;
        const instances = report?.instances ?? [];
        if (report?.active != null) rail.append(element('span', '', `活跃 vGPU ${report.active}`));
        if (card.mdevs.length || card.profiles.length) rail.append(element('span', '', `已创建 mdev ${card.mdevs.length}`));
        if (card.vfTotal > 0) rail.append(element('span', '', card.vfEnabled != null ? `已启用 VF ${card.vfEnabled} / ${card.vfTotal}` : `支持 ${card.vfTotal} 个 VF`));
        if (rail.childElementCount) title.append(rail);
        heading.append(glyph, title);
        box.append(heading);
        physicalMetrics(box, card, detailed, openKeys);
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
            const deadline = setTimeout(() => controller.abort(), 30000);
            try {
                const response = await fetch('/plugins/vgpu-status/status.php', {cache: 'no-store', signal: controller.signal});
                if (!response.ok) throw new Error('status');
                const snapshot = await response.json();
                const content = document.createDocumentFragment();
                const openKeys = new Set(Array.from(body.querySelectorAll('details[open]'), item => item.dataset.vgsKey));
                snapshot.gpus.forEach((card, index) => content.append(gpuCard(card, index, detailed, openKeys)));
                if (!snapshot.gpus.length) content.append(element('p', 'vgs-note', '未检测到由宿主机驱动接管的显卡。未绑定驱动或整卡直通的设备不会显示。'));
                for (const warning of snapshot.warnings) {
                    if (messages[warning] && !snapshot.gpus.some(card => card.sensorNote === warning)) content.append(element('p', 'vgs-warning', messages[warning]));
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
