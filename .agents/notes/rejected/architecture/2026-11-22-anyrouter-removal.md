# Agent Note: 移除 AnyRouter 平台

Status: rejected（2026-11-22，用户要求删除平台功能；2026-12-03 用户要求重新引入，见下方取代说明）

> 本决策已被 [AnyRouter 访问令牌签到与内置免费代理池](../../implemented/architecture/2026-12-03-anyrouter-token-checkin.md)取代；以下内容仅保留删除当时的背景与历史。

## Problem

AnyRouter 接入依赖公开代理池、站长私有代理来源、WAF Cookie 计算和单次签到 POST，维护面覆盖控制器、账号页、SDK、调度、通知、安装种子与专用测试。用户要求删除该平台功能，只保留 AgentRouter。

## Decision

删除 AnyRouter 的控制器、账号视图、客户端与 WAF 实现、代理池、私有代理设置、执行器、任务注册、安装种子、导航、帮助说明、后台设置、路由、环境变量和专用测试。原共享的 `ProxyEndpoint` 校验/解析能力保留给 AgentRouter，迁至 `extend/agentrouter/ProxyEndpoint.php` 并更新全部引用。

用户任务列表从退役平台过滤列表中排除 `anyrouter`，旧安装中已存在的任务定义和运行日志保留但不再执行或展示。统一调度白名单不再接受该平台。其凭据字段从防火墙白名单、蜜罐控制器名单、账号跨用户唯一性名单和通知显示名中移除。

[移除回归](../../../../tests/FeatureRemovalTest.php)钉住公共动作不存在、类与资源文件不存在、任务不受调度支持、内置目录不含定义、查询不补建任务、路由/种子/部署配置无残留，并断言 AgentRouter 的 `ProxyEndpoint` 仍存在。

## Alternatives considered

**只停用任务并隐藏入口。** 控制器、路由、代理设置和 SDK 仍会保留可访问面与凭据处理路径；用户要求的是删除平台功能，不是暂停。

**同时删除共享的 `ProxyEndpoint`。** 它已被 AgentRouter 的客户端、连接、订阅、relay 与后台设置复用，直接删除会导致 AgentRouter 无法编译；迁移到 AgentRouter 命名空间可以彻底移除 AnyRouter 而不复制第四份代理校验逻辑。

**把 `anyrouter_private.proxy` 配置继续留在共享配置加载中。** 平台已不存在，私有代理来源没有消费者；保留前缀只会扩大敏感配置暴露面。

**把历史任务行和日志一并删除。** 历史记录属于既有数据，删除会破坏审计；过滤查询并停止调度足以让功能不可达。

## Consequences

旧安装无需改表；`cloud_tasks` 中的 AnyRouter 行不会自动补建，也不会出现在用户或管理员任务列表。未提交的 `runtime/anyrouter-proxies.json` 为运行时缓存，升级后不再生成，可手动清理。AnyRouter 专属离线测试随之删除，枚举测试文件名的脚本需要同步更新。