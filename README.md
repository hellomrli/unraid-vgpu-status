# Unraid GPU / vGPU 状态

在 Unraid 的 **Dashboard** 上查看宿主机正在管理的显卡。无需选择厂商：插件按 PCI 设备、绑定的驱动和实际读到的指标生成面板；未绑定驱动或整卡直通的设备不显示，空闲但已启用的卡仍会显示。点击 **查看显卡详情**，或进入 **Tools → GPU / vGPU 状态**，可以查看设备和虚拟机分配。插件只读，不依赖 [GPU Statistics](https://github.com/thor2002ro/gpustat-unraid)。

![仪表盘布局示例：整卡的主要读数和短条在上，两台虚拟机各自的用量与配额在下](docs/dashboard-preview.png)

*Intel SR-IOV 浅色示例；另见 [NVIDIA vGPU 深色示例](docs/nvidia-preview.png)。两张都是新版 Dashboard 使用模拟数据的浏览器截图，不是实机性能报告。插件不含演示模式，不会在没有读数时填入示例值。*

## 安装

适用于 Unraid 6.12 及以上。**不需要原版 GPU Statistics**：可以先卸载原版，也可以让两个面板并存；请保留宿主机驱动和用于 NVIDIA vGPU 的 vGPU Manager。这个插件侧重虚拟化分配，并不替代原版的所有 AMD / Intel 专用指标。

在 **Plugins → Install Plugin** 粘贴以下地址并点击 **Install**：

```text
https://github.com/hellomrli/unraid-vgpu-status/releases/latest/download/vgpu-status.plg
```

刷新 **Dashboard** 即可看到 **GPU / vGPU 状态**。若面板被隐藏，可在内容管理器中启用。后续在 Plugins 页面检查更新；如果之前装过没有更新源的本地版本，手动安装上面的公开版一次即可。

离线安装：从 [Releases](https://github.com/hellomrli/unraid-vgpu-status/releases) 下载同一版本的 `vgpu-status.plg` 和 `vgpu-status.plg.sha256`。在下载目录执行 `sha256sum -c vgpu-status.plg.sha256`，将 `.plg` 复制到 Unraid 的 `/tmp/vgpu-status.plg`，然后执行 `plugin install /tmp/vgpu-status.plg`。安装包已内嵌运行文件，不需要在 Unraid 上安装 Python。卸载用 **Plugins → Remove** 或 `plugin remove vgpu-status.plg`，不会改变驱动或虚拟机配置。

## 能看到什么

每张卡独立分成两层，Dashboard 和 Tools 都能看到：

1. **物理 GPU 总览**：卡名下方突出显示利用率、温度和功耗，再用成对的数字行显示显存、频率、引擎等。短条只用于百分比或有已知上限的读数。窄面板自动排成单列，PCI 地址等标识可在「设备与采集信息」中展开。Intel 等只提供各引擎占用率时直接标出引擎名，不用平均值冒充总负载。
2. **虚拟实例资源**：在所属物理卡下按实例、mdev 或 VF 分行标识虚拟机与设备 ID；同一虚拟机的多块 vGPU 不会合并。**实时占用**（GPU、已用显存、编解码等）和**分配与容量**（分配显存、地址空间、上下文等配额）分别列出。仪表盘不截断实例；大量没有读数或 VM 归属信息的 VF 可展开查看。

| 数据源 | 显示内容 |
| --- | --- |
| Intel `i915` / `xe` | 内置采集器通过 Linux `perf_event_open` 直接采样驱动的性能计数器（PMU）。`i915` 按引擎报告忙碌时间、按驱动能力报告 RC6、频率和中断；可明确归属的集显还能读取 GPU 能耗和系统 IMC 读写。`xe` 从指定设备的 DRM 接口枚举 GT 和引擎，读取其活动 / 总时钟计数。两者均保留 sysfs 频率和传感器；不需要 Intel GPU TOP、`perf` 命令或 PHP FFI。 |
| AMD `amdgpu` / `radeon` | 内核提供的 GPU / 显存带宽利用率、显存和 GTT、核心 / 显存频率、温度、功耗、核心电压和风扇等无需额外工具。若安装支持 `-p` 的 `radeontop`，按 DRM 节点补充纹理、顶点、着色器、深度、编解码等该卡实际报告的读数。 |
| 宿主机绑定 NVIDIA 驱动的卡 | 使用 `nvidia-smi` 按 PCI 地址读取驱动版本、GPU / 显存带宽 / 编解码利用率、显存、频率、温度、功耗和风扇等。没有这种卡时不调用 `nvidia-smi`，也不显示 NVIDIA 提示。`nouveau` 使用内核数据。 |
| NVIDIA vGPU Manager | 仅在 `nvidia-smi vgpu -q` 为该卡返回有效报告时显示 vGPU 数和实例。字段包括虚拟机、配置、ID / UUID、帧缓冲、引擎利用率、编码会话 / 实际编码帧率、客户机驱动和授权。配置的帧率上限不是实际帧率。普通 NVIDIA 卡不会显示空的 vGPU 栏。 |
| Linux PCI / DRM / mdev sysfs | PCIe 速率与宽度、DRM 节点、运行时电源状态和 IOMMU 组；有相应设备时列出 mdev、配置可用数和 SR-IOV VF。宿主机管理的物理卡下面已直通给 VM 的 VF 仍然列出。 |
| 运行中虚拟机的 libvirt XML（可选） | 按 domain UUID、mdev UUID 或直通 VF 的宿主 PCI 地址匹配虚拟机；不按列表顺序或相似名称猜测。 |

**每实例数据取决于虚拟化驱动。** NVIDIA vGPU 使用该实例自己的帧缓冲和利用率报告；只有 UUID 明确匹配才与同卡的 mdev 合并显示。SR-IOV 使用各自 VF 的 PCI 设备计数器，不读取物理卡的数值填充 VF。若驱动暴露 Intel `i915` 的每 VF / GT 配额、`xe` 的每 VF 显存配额，或 GVT-g 的 mdev 配置，也会显示。GGTT / GM 配额是图形地址空间，不是实时显存用量。如果直通后的 VF 只在客户机里提供利用率，面板会标明宿主驱动未报告，而不是显示 `0%`。VF、它承载的 mdev 和驱动报告不能直接相加。

**Intel 直接采样的范围**：内置采集器在约 250 毫秒内取两次读数。`i915` 引擎利用率是忙碌纳秒增量 / 计数器实际运行纳秒增量。`xe` 同组读取同一 GT、引擎和 PCI 功能的 `engine-active-ticks` 与 `engine-total-ticks`；驱动支持 `function` 选择器时，按物理卡的 `virtfnN` 把功能 `N+1` 的数据归到对应 VF。此时 `PF` 是宿主功能，不代表所有 VF 总和；“VF 时间片”是该引擎在分给此 VF 的时间内的忙碌比例，不是其占整卡的百分比。未获得可用分母不显示读数。没有逐 VF 事件的 `i915` 不会把物理引擎负载填到 VF。

支持 Intel XPU-SMI 的设备仍可用 `xpu-smi` 补充设备级读数或每个 VF 的显存容量使用率等。它是可选项，普通 Intel 核显不保证支持；返回的显存百分比不会被当成显存带宽，也不会换算成猜测的 MiB 数。

**三种数字不是一回事：**“活跃 vGPU”来自 NVIDIA 宿主驱动；“已创建 mdev”表示内核中存在的设备，不保证客户机正在使用它；“当前可创建”是特定父设备、特定配置在采样时的可用数。共享同一显存和硬件资源的配置不能相加。VF 也不等于活跃 vGPU。

## 前提与排查

- 完整的 NVIDIA 实例指标要求宿主机已安装与硬件匹配的 **NVIDIA vGPU Manager**。先在 **Unraid 宿主机**（不是虚拟机或容器）运行 `nvidia-smi` 和 `nvidia-smi vgpu -q`。普通 NVIDIA 驱动通常只能提供物理卡指标；整卡绑定 `vfio-pci` 后宿主机也可能读不到运行指标。
- **只有设备信息、没有利用率，不代表是设置错了。** 在宿主机运行 `ls /sys/bus/event_source/devices/`，核对有没有 `i915`、`i915_<PCI 地址>` 或 `xe_<PCI 地址>`（地址中的冒号换为下划线）。插件只用能明确归属到此卡的 PMU。若内核未注册计数器、没有导出相应事件，或 WebGUI 没有读取权限，仍会展示已有传感器和配额。不要为了显示负载关闭宿主机安全限制。AMD 如需更细的引擎读数，可安装 Radeon TOP。
- 缺失指标自动隐藏；驱动明确报告的 `0%`、`0 RPM` 或零个实例仍然显示。只有部分设备提供某个字段时，设备表中的其余单元格用 `—` 表示未知。核显未报告专用显存时不会用系统内存冒充显存。
- mdev 与 VF 来自 `/sys/bus/mdev/devices/` 和 `/sys/bus/pci/devices/`；名称匹配只读取 `/run/libvirt/qemu/*.xml` 中的运行状态，libvirt 不可用不影响其余指标。AMD / Intel 不依赖额外工具，也不保证提供 NVIDIA 式的每实例利用率。
- 页面默认每 10 秒刷新，标签页隐藏时暂停轮询。多个页面可复用 `/run/vgpu-status/` 中 5 秒内的快照；不会持续写启动盘，也没有后台采集进程。需要排查时，可执行 `php /usr/local/emhttp/plugins/vgpu-status/status.php` 查看采集的 JSON。

## 从源码构建

开发机需要 Python 3 和官方 [Zig 0.15.2](https://ziglang.org/download/#release-0.15.2) 工具链。将 `zig` 加入 `PATH`（或用 `ZIG` 指定可执行文件）后运行 `python3 scripts/build.py`。构建会将 `native/intel-pmu.c` 静态编译为 x86-64 Linux 程序，并与 `plugin/` 的 WebGUI 文件一起内嵌进 `dist/vgpu-status.plg`。Unraid 用原生 `Type="base64"` 安装二进制；不在宿主机编译、下载额外运行时或启动后台进程。

采集器的 `xe-engines <DRM 节点>` 返回 GT、引擎类和实例号；`sample <PMU 类型>/<CPU>/<十六进制事件>[:<配对事件>] ...` 在同一窗口读取各组，按输入序号输出「序号、计数增量、实际运行纳秒、配对计数增量」。未成功读取的组不输出。不需要手写事件号：PHP 会从该设备的 PMU `events/` 和 `format/` 读取配置。

`main` 分支和拉取请求在 GitHub Actions 上从源码重新构建并校验安装包。维护者发布时，更新 `scripts/build.py` 中的 `VERSION` 与变更说明，重建并提交 `dist/vgpu-status.plg` 后推送同版本的 `v<版本>` 标签。标签构建通过后，Actions 会将该次云构建的 `.plg` 和 SHA-256 文件一起发布到 GitHub Releases；版本不匹配不会发布。

仪表盘接入方式参考 [thor2002ro/gpustat-unraid](https://github.com/thor2002ro/gpustat-unraid)；vGPU 字段参考 [NVIDIA vGPU User Guide：使用 nvidia-smi 查看实例详情](https://docs.nvidia.com/vgpu/15.0/grid-vgpu-user-guide/index.html#get-vgpu-details-nvidia-smi)。本插件不提供驱动、授权或 vGPU 创建 / 修改功能。
