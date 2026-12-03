SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
SET AUTOCOMMIT = 0;
START TRANSACTION;
SET time_zone = "+00:00";

CREATE TABLE `cloud_accounts` (
                                  `id` int(11) NOT NULL,
                                  `uid` int(11) NOT NULL,
                                  `type` varchar(255) DEFAULT NULL,
                                  `user_id` varchar(255) DEFAULT NULL,
                                  `data` text,
                                  `timing` varchar(255) DEFAULT NULL,
                                  `cooling` varchar(255) DEFAULT NULL,
                                  `addtime` datetime DEFAULT NULL,
                                  `state` tinyint NOT NULL DEFAULT '1',
                                  `zid` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cloud_captcha` (
                                 `id` int(11) NOT NULL,
                                 `type` int(1) DEFAULT '1' COMMENT '类型',
                                 `code` varchar(64) DEFAULT NULL COMMENT '验证码',
                                 `send` varchar(255) NOT NULL COMMENT '收件人',
                                 `time` varchar(255) NOT NULL COMMENT '添加时间',
                                 `ip` varchar(45) NOT NULL COMMENT 'ip地址',
                                 `status` int(11) NOT NULL DEFAULT '0' COMMENT '状态'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cloud_configs` (
                                 `k` varchar(255) NOT NULL DEFAULT '',
                                 `v` text
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `cloud_configs` (`k`, `v`) VALUES
                                           ('login_system_type', '2'),
                                           ('reExecute_time', '300'),
                                           ('interval', '50'),
                                           ('reg_close', '0'),
                                           ('mail_invalid', '0'),
                                           ('bark_enabled', '0'),
                                           ('is_netease_tool', '0'),
                                           ('netease_tool_limit', '3'),
                                           ('reg_free_quota', '0'),
                                           ('reg_free_quota_num', '0');

CREATE TABLE `cloud_info` (
                              `sysid` int(11) NOT NULL,
                              `last` datetime DEFAULT NULL,
                              `times` bigint unsigned NOT NULL DEFAULT '0'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `cloud_info`(`sysid`, `last`) VALUES
    ('100', NULL);

CREATE TABLE `cloud_jobs` (
                              `id` int(11) NOT NULL,
                              `uid` int(11) DEFAULT NULL,
                              `type` varchar(255) DEFAULT NULL,
                              `user_id` varchar(255) DEFAULT NULL,
                              `do` varchar(255) DEFAULT NULL,
                              `data` text,
                              `state` tinyint NOT NULL DEFAULT '0',
                              `nextExecute` bigint unsigned NOT NULL DEFAULT '0',
                              `lastExecute` datetime DEFAULT NULL,
                              `zid` int(11) NOT NULL DEFAULT '1'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cloud_kms` (
                             `id` int(11) NOT NULL,
                             `uid` int(11) DEFAULT NULL,
                             `type` varchar(255) DEFAULT NULL,
                             `km` varchar(255) DEFAULT NULL,
                             `value` varchar(255) DEFAULT NULL,
                             `useid` int(11) DEFAULT '0',
                             `addtime` varchar(255) DEFAULT NULL,
                             `usetime` datetime DEFAULT NULL,
                             `zid` int(11) NOT NULL DEFAULT '1'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cloud_notice` (
                                `id` int(11) NOT NULL,
                                `type` int(11) DEFAULT '1',
                                `title` varchar(255) DEFAULT '',
                                `content` text,
                                `alert` int(11) DEFAULT '0',
                                `sort` int(11) DEFAULT '0',
                                `addtime` varchar(255) DEFAULT NULL,
                                `zid` int(11) DEFAULT '1'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;



CREATE TABLE `cloud_tasks` (
                               `id` int(11) NOT NULL,
                               `type` varchar(64) DEFAULT NULL,
                               `name` varchar(255) DEFAULT NULL,
                               `describe` varchar(255) DEFAULT NULL,
                               `icon` varchar(255) DEFAULT NULL,
                               `execute_name` varchar(64) DEFAULT NULL,
                               `execute_url` varchar(255) DEFAULT NULL,
                               `execute_rate` int unsigned NOT NULL DEFAULT 86400,
                               `more` int(11) DEFAULT NULL,
                               `state` int(11) DEFAULT '1',
                               `vip` int(11) DEFAULT NULL,
                               `time` varchar(255) DEFAULT NULL,
                               `order` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT INTO `cloud_tasks` (`id`, `type`, `name`, `describe`, `icon`, `execute_name`, `execute_url`, `execute_rate`, `more`, `state`, `vip`, `time`, `order`) VALUES
                                                                                                                                                                 (1, 'netease', '每日签到', '网页和安卓签到得云贝', 'si si-music-tone-alt', 'sign', NULL, '86400', 0, 1, 1, '2022-01-01 00:00:00', 1),
                                                                                                                                                                 (2, 'netease', '每日登录', '升级必备任务', 'si si-flag', 'login_work', NULL, '86400', 0, 1, 1, '2022-01-01 00:00:00', 2),
                                                                                                                                                                 (3, 'netease', '音乐人任务', '音乐人必备任务', 'si si-heart', 'musician_task', NULL, '86400', 1, 1, 1, '2022-01-01 00:00:00', 3),
                                                                                                                                                                 (4, 'netease', '合伙人评分', '合伙人必备任务', 'si si-trophy', 'evaluate', NULL, '86400', 1, 1, 1, '2022-01-01 00:00:00', 4),
                                                                                                                                                                 (5, 'netease', '每日300首', '升级必备任务', 'si si-earphones', 'daka_new', NULL, '86400', 1, 1, 1, '2022-01-01 00:00:00', 5),
                                                                                                                                                                 (6, 'bilibili', '漫画任务', '漫画签到、分享', 'si si-drawer', 'manga', NULL, '86400', 0, 1, 1, '2022-01-01 00:00:00', 4),
                                                                                                                                                                 (12, 'bilibili', '兑换硬币', '银瓜子兑换硬币', 'si si-game-controller', 'silver2coin', NULL, '86400', 0, 1, 1, '2022-01-01 00:00:00', 10),
                                                                                                                                                                 (13, 'bilibili', '每日观看', '观看视频（主站任务）', 'si si-camcorder', 'watchaid', NULL, '86400', 0, 1, 1, '2022-01-01 00:00:00', 2),
                                                                                                                                                                 (17, 'bilibili', '每日投币', '投币视频（主站任务）', 'si si-badge', 'coinadd', NULL, '86400', 1, 1, 1, '2022-01-01 00:00:00', 4),
                                                                                                                                                                 (18, 'netease', '云贝任务', '完成云贝中心多项任务', 'si si-fire', 'yunbei_task', NULL, '86400', 0, 1, 1, '2022-01-01 00:00:00', 6),
                                                                                                                                                                 (19, 'netease', 'VIP成长任务', '黑胶乐签、VIP听歌与成长值领取', 'si si-diamond', 'vip_growth_task', NULL, '86400', 0, 1, 0, '2026-07-31 00:00:00', 7),
                                                                                                                                                                  (20, 'bilibili', '每日经验任务', '核验登录、观看与投币基础经验，等待到账时自动复查', 'si si-graduation', 'dailyexperience', NULL, '86400', 0, 1, 0, '2026-08-02 00:00:00', 2),
                                                                                                                                                                 (21, 'bilibili', '大会员每日经验', '按官方协议领取大会员每日经验，非大会员安全跳过', 'si si-diamond', 'vipexperience', NULL, '86400', 0, 1, 0, '2026-08-02 00:00:00', 3),
                                                                                                                                                                 (22, 'bilibili', '大会员积分任务', '积分签到与可领取福利，积分用于兑换权益，不计入等级经验', 'si si-present', 'vippoints', NULL, '86400', 0, 1, 0, '2026-11-11 00:00:00', 5),
                                                                                                                                                                 (23, 'anyrouter', '每日签到', '使用访问令牌完成 AnyRouter 每日签到', 'fa fa-calendar-check-o', 'sign_in', NULL, '86400', 0, 1, 1, '2026-12-03 00:00:00', 1),
                                                                                                                                                                  (24, 'agentrouter', '每日签到', '重新登录并退出完成 AgentRouter 每日签到', 'fa fa-sign-in', 'sign_in', NULL, '86400', 0, 1, 1, '2026-11-16 00:00:00', 1);

CREATE TABLE `cloud_task_logs` (
                                   `id` int(11) NOT NULL,
                                   `type` varchar(255) DEFAULT NULL,
                                   `user_id` varchar(255) DEFAULT NULL,
                                   `do` text,
                                   `response` text,
                                   `addtime` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cloud_users` (
                               `uid` int(11) NOT NULL,
                               `web_id` int(11) DEFAULT NULL,
                               `username` varchar(255) NOT NULL,
                               `password` varchar(255) NOT NULL,
                               `token` varchar(255) DEFAULT NULL,
                               `qq` varchar(255) DEFAULT NULL,
                               `mail` varchar(255) DEFAULT NULL,
                               `nickname` varchar(255) DEFAULT NULL,
                               `quota` int(11) DEFAULT '0',
                               `vip_start` date DEFAULT NULL,
                               `vip_end` date DEFAULT NULL,
                               `power` int(11) DEFAULT NULL,
                               `login_ip` varchar(255) DEFAULT NULL,
                               `login_city` varchar(255) DEFAULT NULL,
                               `login_time` varchar(255) DEFAULT NULL,
                               `sid` text,
                               `state` tinyint NOT NULL DEFAULT '1'
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cloud_user_notifications` (
                                                `uid` int(11) NOT NULL,
                                                `web_id` int(11) NOT NULL,
                                                `bark_token` varchar(255) NOT NULL DEFAULT '',
                                                `updated_at` datetime NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cloud_user_notification_preferences` (
    `uid` int unsigned NOT NULL,
    `web_id` int unsigned NOT NULL,
    `settings` text NOT NULL,
    `enabled` tinyint unsigned NOT NULL DEFAULT 0,
    `summary_enabled` tinyint unsigned NOT NULL DEFAULT 0,
    `next_summary_at` bigint unsigned NOT NULL DEFAULT 0,
    `updated_at` bigint unsigned NOT NULL,
    PRIMARY KEY (`uid`,`web_id`),
    KEY `idx_notification_summary_due` (`enabled`,`summary_enabled`,`next_summary_at`,`uid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cloud_notification_outbox` (
    `id` bigint unsigned NOT NULL AUTO_INCREMENT,
    `uid` int unsigned NOT NULL,
    `web_id` int unsigned NOT NULL,
    `event_key` char(64) NOT NULL,
    `event_type` varchar(32) NOT NULL,
    `channel` varchar(16) NOT NULL,
    `title` varchar(240) NOT NULL,
    `body` text NOT NULL,
    `url` varchar(512) NOT NULL DEFAULT '',
    `status` tinyint unsigned NOT NULL DEFAULT 0,
    `attempts` int unsigned NOT NULL DEFAULT 0,
    `available_at` bigint unsigned NOT NULL,
    `created_at` bigint unsigned NOT NULL,
    `finished_at` bigint unsigned NOT NULL DEFAULT 0,
    `last_error` varchar(255) NOT NULL DEFAULT '',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_notification_event` (`uid`,`web_id`,`event_key`,`channel`),
    KEY `idx_notification_delivery_due` (`status`,`available_at`,`id`),
    KEY `idx_notification_user` (`uid`,`web_id`,`id`),
    KEY `idx_notification_finished` (`status`,`finished_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cloud_notification_task_results` (
    `id` bigint unsigned NOT NULL AUTO_INCREMENT,
    `uid` int unsigned NOT NULL,
    `web_id` int unsigned NOT NULL,
    `run_date` date NOT NULL,
    `type` varchar(24) NOT NULL,
    `account_id` varchar(255) NOT NULL,
    `task_key` varchar(80) NOT NULL,
    `task_name` varchar(200) NOT NULL,
    `status` varchar(16) NOT NULL,
    `message` text NOT NULL,
    `updated_at` bigint unsigned NOT NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uniq_notification_task_day` (`uid`,`web_id`,`run_date`,`type`,`account_id`,`task_key`),
    KEY `idx_notification_result_retention` (`run_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cloud_weblist` (
                                 `web_id` int(11) NOT NULL COMMENT '站点编号',
                                 `user_qq` varchar(255) DEFAULT NULL COMMENT '联系QQ',
                                 `mail` varchar(20) DEFAULT NULL,
                                 `webname` varchar(255) DEFAULT NULL,
                                 `title` varchar(20) DEFAULT NULL,
                                 `domain` varchar(255) DEFAULT NULL,
                                 `domain2` varchar(255) DEFAULT NULL,
                                 `keywords` varchar(255) DEFAULT NULL,
                                 `description` varchar(255) DEFAULT NULL,
                                 `qun` varchar(225) DEFAULT NULL,
                                 `start_time` date DEFAULT NULL COMMENT '开始时间',
                                 `icp` varchar(255) DEFAULT NULL,
                                 `index_template` VARCHAR(20) NOT NULL DEFAULT 'default',
                                 `login_template` VARCHAR(20) NOT NULL DEFAULT 'default',
                                 `index_bg` varchar(255) NOT NULL DEFAULT '/static/media/photos/background.jpg' COMMENT '首页背景',
                                 `index_mode` int(11) NULL,
                                 `index_url` varchar(64) NULL,
                                 `web_key` varchar(255) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


ALTER TABLE `cloud_accounts`
    ADD PRIMARY KEY (`id`),
    ADD UNIQUE KEY `udx_accounts_identity` (`uid`,`type`(32),`user_id`(128)),
    ADD KEY `idx_accounts_user` (`uid`,`type`(32),`state`,`id`),
    ADD KEY `idx_accounts_lookup` (`type`(32),`user_id`(128),`state`),
    ADD KEY `idx_accounts_site` (`zid`,`id`);

ALTER TABLE `cloud_captcha`
    ADD PRIMARY KEY (`id`);

ALTER TABLE `cloud_configs`
    ADD PRIMARY KEY (`k`);

ALTER TABLE `cloud_info`
    ADD PRIMARY KEY (`sysid`);

ALTER TABLE `cloud_jobs`
    ADD PRIMARY KEY (`id`),
    ADD UNIQUE KEY `udx_jobs_identity` (`uid`,`type`(32),`user_id`(128),`do`(64)),
    ADD KEY `idx_jobs_due` (`type`(32),`state`,`nextExecute`,`id`),
    ADD KEY `idx_jobs_account` (`uid`,`type`(32),`user_id`(128),`state`),
    ADD KEY `idx_jobs_lookup` (`type`(32),`user_id`(128),`do`(64),`state`);

ALTER TABLE `cloud_kms`
    ADD PRIMARY KEY (`id`),
    ADD KEY `idx_kms_redeem` (`km`(64),`zid`,`useid`),
    ADD KEY `idx_kms_site` (`zid`,`useid`,`id`);

ALTER TABLE `cloud_notice`
    ADD PRIMARY KEY (`id`) USING BTREE,
    ADD KEY `idx_notice_site` (`zid`,`type`,`sort`,`addtime`);



ALTER TABLE `cloud_tasks`
    ADD PRIMARY KEY (`id`),
    ADD UNIQUE KEY `udx_type_execute_name` (`type`,`execute_name`);

ALTER TABLE `cloud_task_logs`
    ADD PRIMARY KEY (`id`),
    ADD KEY `idx_task_logs_account` (`type`(32),`user_id`(128),`addtime`,`id`),
    ADD KEY `idx_task_logs_retention` (`addtime`,`id`);

ALTER TABLE `cloud_users`
    ADD PRIMARY KEY (`uid`),
    ADD UNIQUE KEY `udx_users_username` (`username`),
    ADD KEY `idx_users_site_state` (`web_id`,`state`,`uid`),
    ADD KEY `idx_users_qq` (`qq`(64)),
    ADD KEY `idx_users_mail` (`mail`(128));

ALTER TABLE `cloud_user_notifications`
    ADD PRIMARY KEY (`uid`),
    ADD KEY `idx_user_notifications_site` (`web_id`,`uid`);

ALTER TABLE `cloud_weblist`
    ADD PRIMARY KEY (`web_id`),
    ADD KEY `idx_weblist_domain` (`domain`(128)),
    ADD KEY `idx_weblist_domain2` (`domain2`(128));


ALTER TABLE `cloud_accounts`
    MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `cloud_captcha`
    MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `cloud_jobs`
    MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `cloud_kms`
    MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `cloud_notice`
    MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;


ALTER TABLE `cloud_tasks`
    MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `cloud_task_logs`
    MODIFY `id` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `cloud_users`
    MODIFY `uid` int(11) NOT NULL AUTO_INCREMENT;

ALTER TABLE `cloud_weblist`
    MODIFY `web_id` int(11) NOT NULL AUTO_INCREMENT COMMENT '站点编号';
COMMIT;
SET AUTOCOMMIT = 1;
