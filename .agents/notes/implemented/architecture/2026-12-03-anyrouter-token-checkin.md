# Agent Note: AnyRouter 访问令牌签到与内置免费代理池

Status: implemented（2026-12-03，用户要求重新引入）

## Problem

AnyRouter 曾在 [2026-11-22 的删除决策](../../rejected/architecture/2026-11-22-anyrouter-removal.md)中按当时要求彻底移除。2026-12-03 用户明确要求重新新增 AnyRouter 自动签到，参考
[7788dev/anyrouter-check-in](https://github.com/7788dev/anyrouter-check-in) 的令牌模式，并使用内置免费代理 IP 池。原实现依赖 `session` Cookie、`new-api-user` 和账号密码登录，已不符合本次需求，也扩大了凭据保存面。

## Decision

- [客户端](../../../../extend/anyrouter/Client.php)使用个人访问令牌：请求头为 `Authorization: Bearer <access_token>`。不保存账号密码、Cookie 或 `new-api-user`。绑定验证只发送 `GET /api/user/self`；页面访问只展示上次保存的资料，不访问上游。
- 每个签到执行固定为：匿名 `GET /api/status` 探活筛选代理 → `GET /api/user/self` → `GET /api/user/checkin?month=YYYY-MM` → 至多一次 `POST /api/user/checkin` → 签到后 `GET /api/user/self`。只有读取资料后的显式 POST 代表签到；HTTP 200、页面 success 字样或登录动作都不视为签到成功。POST 遇到 WAF 挑战只报告可重试，绝不重放。
- [WAF](../../../../extend/anyrouter/WafCookie.php)沿用已观测的 ACW v2 置换与 XOR：只读 GET 最多刷新两次；`acw_tc` / `cdn_sec_tc` 由同一 Cookie jar 保存；不执行远程脚本。一次执行只使用一个代理出口。
- 签到奖赏只读取响应中的 `quota_awarded`（额度单位 500000 = 1 美元）；没有该字段时日志只报告签到完成，不用余额差额推算。余额与请求次数按 `/api/status` 的 `quota_per_unit` / `display_in_currency` 展示，读取失败显示暂不可用。
- [代理池](../../../../app/service/AnyRouterProxyPool.php)默认使用 [monosans/proxy-list](https://github.com/monosans/proxy-list) 的内置 HTTP / SOCKS5 列表及镜像。候选探测不带账号凭据；已验证节点、候选与游标保存在 `runtime/anyrouter-proxies.json` 私有缓存，最多缓存 3 个订阅成功节点；扫描有候选数、并发和时长上限，缓存与来源指纹绑定。
- [代理设置](../../../../app/service/AnyRouterProxySettings.php)保存在 `configs` 的 `anyrouter_private.proxy`，不进入共享 `sys` 缓存，也不读取环境变量。站长可在后台编辑内置列表、切换订阅链接或常规 HTTP / SOCKS5 代理；普通用户账号可选「平台代理 / 自有代理」，自有代理失败不回退公开池。选择与保存共用 `anyrouter-platform-proxy` 安装级锁，锁持续到执行完成。
- 任务、安装种子、账号页、路由、统一调度、通知显示名、账号跨用户唯一性、防火墙凭据白名单全部恢复。签到采用次日计划：首次设置从次日开始，当天需要运行使用补挂；该规则区别于 AgentRouter 的首次当天生效。

## Alternatives considered

**恢复旧 Cookie + `new-api-user` 实现。** 需要用户从浏览器导出会话 Cookie，且登录、WAF Cookie 与签到均绑定旧出口；用户本次明确要求令牌签到，保存会话 Cookie 也扩大了敏感凭据面。

**只读参考仓库的 `CHECKIN_PROXY_URL` 环境变量。** 参考脚本自身只接受一个环境变量代理，但用户要求使用内置免费代理池；把平台来源放进环境变量也不符合本仓库"站长配置保存在私有数据库"的既有约定。

**复用 AgentRouter 的平台代理设置与节点解析。** AG 使用订阅作为最低要求，没有内置免费池，默认和来源语义不同；复用会让 AnyRouter 无法开箱即用，且两个平台的锁、缓存和故障统计互相干扰。

**把参考脚本的浏览器 WAF 获取方式搬进 PHP。** 会引入浏览器依赖与额外镜像；现有 ACW v2 解析已能在只读 GET 中完成挑战，未知挑战安全失败即可。

**将登录或资料查询视为签到。** AnyRouter 的签到是显式 `POST /api/user/checkin`，登录/资料查询只用于验证令牌与读取余额；混淆会虚报完成。

**用签到前后余额差计算奖励。** 用户可能在两次读取之间消费额度，余额差不是奖励。只有明确的 `quota_awarded` 才报告获得额度。

## Consequences

- 旧安装无需改表：`configs` 中的私有代理设置按需创建，`cloud_tasks` 由 `Tasks::BUILTIN_TASKS` 幂等补建 AnyRouter 行；安装种子和路由同时恢复。
- `2026-11-22` 删除决策被本记录取代，`FeatureRemovalTest` 中 AnyRouter 的"不可达"断言同步移除；其余退役平台（GLaDOS、Railgun、Heybox 等）的移除断言保持不变。
- 公共免费代理持续可用性不受控：找不到候选时任务按网络故障重试并最终停止，日志提示稍后重试或提供自有代理；站长可改订阅或固定代理。
- 离线回归覆盖客户端令牌协议、WAF、奖励语义、代理池发现/缓存/游标、私有设置与共享配置隔离、真实 HTTP 路由与凭据白名单、账号生命周期和统一调度。真实上游签到仍需站长用自己的 AnyRouter 令牌验证。