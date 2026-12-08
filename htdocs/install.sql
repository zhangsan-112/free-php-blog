-- Dark Cyber HUD & Glassmorphism Personal Blog
-- 兼容 MySQL 5.7+ / 8.0+ 与 MariaDB 10.3+（vmHost / VistaPanel phpMyAdmin 直接导入）

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- 1. 管理员与博主资料表（严禁硬编码密码，首次访问 admin.php 凭 config.php 密钥初始化）
CREATE TABLE IF NOT EXISTS `users` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username` VARCHAR(50) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `display_name` VARCHAR(80) NOT NULL DEFAULT 'Cheser',
  `avatar_url` VARCHAR(255) NOT NULL DEFAULT '',
  `bio` VARCHAR(255) NOT NULL DEFAULT '技术 · 思考 · 生活 · 未来',
  `status_text` VARCHAR(32) NOT NULL DEFAULT 'ONLINE',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_users_username` (`username`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2. 文章表
CREATE TABLE IF NOT EXISTS `posts` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title` VARCHAR(200) NOT NULL,
  `slug` VARCHAR(160) NOT NULL,
  `excerpt` VARCHAR(500) NOT NULL DEFAULT '',
  `content_md` MEDIUMTEXT NOT NULL,
  `cover_url` VARCHAR(255) NOT NULL DEFAULT '',
  `category` VARCHAR(64) NOT NULL DEFAULT '技术分享',
  `status` ENUM('draft','published') NOT NULL DEFAULT 'published',
  `is_pinned` TINYINT(1) NOT NULL DEFAULT 0,
  `views` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_posts_slug` (`slug`),
  KEY `idx_posts_list` (`status`, `is_pinned`, `created_at`),
  KEY `idx_posts_category` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 3. 标签表
CREATE TABLE IF NOT EXISTS `tags` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(50) NOT NULL,
  `slug` VARCHAR(80) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tags_name` (`name`),
  UNIQUE KEY `uk_tags_slug` (`slug`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 4. 文章-标签关联表
CREATE TABLE IF NOT EXISTS `post_tags` (
  `post_id` INT UNSIGNED NOT NULL,
  `tag_id` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`post_id`, `tag_id`),
  KEY `idx_post_tags_tag` (`tag_id`),
  CONSTRAINT `fk_pt_post` FOREIGN KEY (`post_id`) REFERENCES `posts` (`id`) ON DELETE CASCADE,
  CONSTRAINT `fk_pt_tag` FOREIGN KEY (`tag_id`) REFERENCES `tags` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 5. 评论表
CREATE TABLE IF NOT EXISTS `comments` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `post_id` INT UNSIGNED NOT NULL,
  `author_name` VARCHAR(60) NOT NULL,
  `author_email` VARCHAR(120) NOT NULL DEFAULT '',
  `content` TEXT NOT NULL,
  `status` ENUM('approved','hidden') NOT NULL DEFAULT 'approved',
  `ip_hash` CHAR(64) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_comments_post` (`post_id`, `status`, `created_at`),
  CONSTRAINT `fk_comments_post` FOREIGN KEY (`post_id`) REFERENCES `posts` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 6. 动态背景库表
CREATE TABLE IF NOT EXISTS `backgrounds` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name` VARCHAR(80) NOT NULL,
  `type` ENUM('preset','image','video') NOT NULL DEFAULT 'preset',
  `source_type` ENUM('builtin','local','url') NOT NULL DEFAULT 'builtin',
  `file_path` VARCHAR(255) NOT NULL DEFAULT '',
  `media_url` VARCHAR(500) NOT NULL,
  `thumb_url` VARCHAR(500) NOT NULL DEFAULT '',
  `file_size` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `mime_type` VARCHAR(80) NOT NULL DEFAULT '',
  `is_active` TINYINT(1) NOT NULL DEFAULT 0,
  `sort_order` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_bg_active_sort` (`is_active`, `sort_order`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 7. 音乐库表（支持本地上传 <=8MB 与外部直链 URL，LRC 歌词直接存库节省 Inode）
CREATE TABLE IF NOT EXISTS `music_tracks` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `title` VARCHAR(120) NOT NULL,
  `artist` VARCHAR(120) NOT NULL DEFAULT 'Unknown',
  `source_type` ENUM('local','url') NOT NULL DEFAULT 'local',
  `audio_url` VARCHAR(500) NOT NULL,
  `audio_path` VARCHAR(255) NOT NULL DEFAULT '',
  `cover_url` VARCHAR(500) NOT NULL DEFAULT '',
  `cover_path` VARCHAR(255) NOT NULL DEFAULT '',
  `lrc_content` MEDIUMTEXT,
  `duration_sec` INT UNSIGNED NOT NULL DEFAULT 0,
  `file_size` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `mime_type` VARCHAR(80) NOT NULL DEFAULT '',
  `sort_order` INT NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_music_sort` (`sort_order`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 8. 站点与全站视觉默认配置表
CREATE TABLE IF NOT EXISTS `site_settings` (
  `setting_key` VARCHAR(64) NOT NULL,
  `setting_value` MEDIUMTEXT NOT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 9. 备份审计与自动备份状态表
CREATE TABLE IF NOT EXISTS `backup_logs` (
  `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `trigger_type` ENUM('manual','auto_script') NOT NULL DEFAULT 'manual',
  `filename` VARCHAR(160) NOT NULL,
  `file_size` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  `status` ENUM('exported','verified','failed') NOT NULL DEFAULT 'exported',
  `checksum_sha256` CHAR(64) NOT NULL DEFAULT '',
  `note` VARCHAR(255) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_backup_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 10. 站点流量日汇总、每日独立访客去重与最近访客流水表
CREATE TABLE IF NOT EXISTS `traffic_daily` (
  `visit_date` DATE NOT NULL,
  `pv` INT UNSIGNED NOT NULL DEFAULT 0,
  `uv` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`visit_date`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `traffic_visitors` (
  `visit_date` DATE NOT NULL,
  `ip_hash` CHAR(64) NOT NULL,
  PRIMARY KEY (`visit_date`, `ip_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `traffic_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `route` VARCHAR(180) NOT NULL DEFAULT '/',
  `page_label` VARCHAR(120) NOT NULL DEFAULT '首页',
  `device_type` VARCHAR(24) NOT NULL DEFAULT 'Desktop',
  `referer_host` VARCHAR(120) NOT NULL DEFAULT '直接访问',
  `ip_hash` CHAR(16) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_traffic_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- ==========================================================
-- 初始化默认配置（使用 INSERT IGNORE 保证可重复安全执行）
-- ==========================================================
INSERT IGNORE INTO `site_settings` (`setting_key`, `setting_value`) VALUES
('site_title', 'Cheser''s Blog'),
('terminal_prompt', 'root@blog:~$ _'),
('site_subtitle', '技术 · 思考 · 生活 · 未来'),
('owner_name', 'Cheser'),
('owner_status', 'ONLINE'),
('owner_avatar', ''),
('notice_text', '欢迎来到我的极客博客！一起探索技术的无限可能！'),
('site_launch_date', '2024-12-01'),
('auto_backup_enabled', '1'),
('backup_schedule_label', '每月1日 03:00'),
('theme_default', '{"mode":"dark","accent":"#00FF66","blur":18,"opacity":78,"radius":14,"bg_key":"preset:matrix"}'),
('about_md', '# ~/about\n\n> Code · Share · Explore\n\n欢迎来到 **Cheser''s Blog**。\n\n这是一个运行在纯免费 PHP + MySQL 虚拟主机上的极客终端风格个人博客系统，采用 **Dark Cyber HUD × Glassmorphism** 视觉语言，零第三方付费依赖、零 Composer 碎文件膨胀，并配套 Windows 本地每月自动整站快照备份。\n\n## 技术栈特性\n\n| 模块 | 实现方案 | 说明 |\n| :--- | :--- | :--- |\n| 服务端 | Native PHP 8 + PDO | 严格预处理，零外部包，Inode 极简 |\n| 前端界面 | Vanilla JS SPA + CSS Variables | 跨页面切路由音乐不断音，支持实时换肤 |\n| 动态背景 | Canvas 矩阵雨/星海 + 视频直链 | 兼顾视觉冲击与 5GB 空间配额保护 |\n| 容灾备份 | 纯 PHP ZipArchive + PowerShell | 免 Shell 整站导出，服务端 0MB 临时残留 |\n');

-- 初始化 4 个内置动态背景预设（与设计图 2x2 动态背景库一致）
INSERT INTO `backgrounds` (`id`, `name`, `type`, `source_type`, `media_url`, `is_active`, `sort_order`)
VALUES
(1, '矩阵雨', 'preset', 'builtin', 'preset:matrix', 1, 1),
(2, '赛博都市', 'preset', 'builtin', 'preset:cybercity', 0, 2),
(3, '星空粒子', 'preset', 'builtin', 'preset:starfield', 0, 3),
(4, '极简网格', 'preset', 'builtin', 'preset:grid', 0, 4)
ON DUPLICATE KEY UPDATE `name` = VALUES(`name`);

-- 初始化默认标签
INSERT IGNORE INTO `tags` (`id`, `name`, `slug`) VALUES
(1, 'AI-Agent', 'ai-agent'),
(2, 'Linux', 'linux'),
(3, 'GameDev', 'gamedev'),
(4, '技术分享', 'tech-share'),
(5, 'PHP', 'php'),
(6, 'Python', 'python');

-- 初始化示例文章（1 篇置顶档案 + 3 篇示例文章，开箱即呈现设计图视觉效果）
INSERT IGNORE INTO `posts` (`id`, `title`, `slug`, `excerpt`, `content_md`, `category`, `status`, `is_pinned`, `views`, `created_at`) VALUES
(1, '构建你的数字世界', 'build-your-digital-world', '技术 · 思考 · 生活 · 未来 —— 用零成本、可持续演进的极客架构，搭建真正属于自己的长期数字花园。',
'> 一个人的技术之路，从搭建属于自己的数字世界开始...\n\n## 1. 为什么坚持独立博客\n\n在信息流碎片化的时代，独立博客不仅是技术笔记的归档仓，更是沉淀深度思考、构建个人知识图谱的最佳载体。\n\n## 2. 本站架构红线\n\n- **100% 零成本**：运行于免费 PHP + MySQL 虚拟主机，无任何付费 API。\n- **极简文件数**：全站源码不到 40 个文件，远离 Inode 上限。\n- **本地每月自动归档**：通过 Windows 任务计划程序定时拉取整站 ZIP 校验保存。\n\n```bash\n# 查看本地每月备份状态\npowershell -ExecutionPolicy Bypass -File .\\local_backup\\run_backup.ps1\n```\n',
'置顶档案', 'published', 1, 1280, '2025-12-06 10:00:00'),

(2, '从零开始搭建个人博客：技术方案全解析', 'architecture-agent-loop', '对比主流博客搭建方案，从免费主机约束出发拆解纯 PHP + MySQL + Glassmorphism SPA 的全链路实现。',
'> 一个人的技术之路，\n> 从搭建博客开始...\n\n在这个数字化时代，拥有一个属于自己的博客，不仅是技术分享的平台，更是记录思考、沉淀知识的最佳方式。\n\n## 1. 技术方案对比\n\n| 方案 | 优点 | 缺点 | 推荐指数 |\n| :--- | :--- | :--- | :--- |\n| Native PHP + MySQL | 零成本、动态交互强、免构建 | 需关注安全与配额 | ★★★★★ |\n| Hexo | 快速、简洁 | 需要 Node.js | ★★★★☆ |\n| Hugo | 极快、轻量 | 学习成本高 | ★★★★☆ |\n| WordPress | 插件丰富 | 资源占用大、Inode 多 | ★★★☆☆ |\n\n## 2. 环境搭建步骤\n\n在 vmHost / VistaPanel 面板创建 MySQL 数据库，通过 phpMyAdmin 导入 `install.sql`，将 `config.example.php` 改为 `config.php` 并填入真实凭据即可上线。\n\n```python\ndef create_blog():\n    print("Hello, Cyber World!")\n    return "My Blog"\n```\n\n```bash\n# 检查本地 PHP 内置服务器预览\nphp -S 127.0.0.1:8080 -t htdocs\n```\n\n## 3. 主题配置与毛玻璃参数\n\n点击顶部导航栏右侧的调色盘按钮，即可打开 `SYSTEM_VISUAL_CONFIG` 实时换肤抽屉：自由调节背景模糊度（BLUR）、卡片透明度（OPACITY）、边框圆角（RADIUS）与 6 套霓虹主色调，访客偏好自动持久化到 `localStorage`。\n\n## 4. 音频与空间管理\n\n底部悬浮控制台支持跨页面 SPA 连续播放不断音，并内置 LRC 实时滚动歌词与动态频谱；后台 `[05] 空间监控与备份` 实时追踪 5GB 配额与 Inode 数。\n\n## 5. 总结与展望\n\n把复杂度留给优雅的原生实现，把控制权与数据永远握在自己手中。\n',
'技术分享', 'published', 0, 870, '2025-12-05 14:30:00'),

(3, 'AI Agent 时代：智能体开发实战指南', 'ai-agent-practical-guide', '探索下一代 AI Agent 的工具调用循环、上下文预算控制与确定性工程落地实践。',
'> 让智能体在清晰边界内可靠协作，比盲目堆砌 Prompt 更重要。\n\n## 1. Agent Loop 核心循环\n\n现代智能体的核心是 **感知（Observe）→ 规划（Plan）→ 执行（Act）→ 校验（Verify）** 的闭环。\n\n## 2. 工具安全与最小权限\n\n- 严格隔离凭据与源码，避免硬编码密钥。\n- 对写操作与外部调用增加显式鉴权与幂等保护。\n\n```python\nfor step in range(max_steps):\n    action = planner.decide(context)\n    result = sandbox.execute(action)\n    if verifier.passed(result):\n        break\n```\n',
'技术分享', 'published', 0, 632, '2025-12-03 20:15:00'),

(4, 'UE5 游戏开发入门：从零到实战', 'ue5-gamedev-from-zero', '虚拟引擎 5 核心渲染管线 Nanite 与 Lumen 原理速览，以及独立开发者的性能调优清单。',
'> 掌握底层渲染与状态机设计，让每一个画面都稳定跑在 60 FPS。\n\n## 1. Nanite 与 Lumen 基础\n\nNanite 虚拟微多边形几何体大幅降低了手工制作 LOD 的成本，而 Lumen 提供实时动态全局光照。\n\n## 2. 独立项目资产管理\n\n保持目录结构克制与命名规范一致，能显著降低中后期的构建与打包维护成本。\n',
'游戏开发', 'published', 0, 514, '2025-12-01 18:00:00');

-- 关联示例文章与标签
INSERT IGNORE INTO `post_tags` (`post_id`, `tag_id`) VALUES
(1, 1), (1, 2), (1, 3),
(2, 4), (2, 5), (2, 2),
(3, 1), (3, 6), (3, 4),
(4, 3), (4, 4);

-- 初始化示例评论
INSERT IGNORE INTO `comments` (`id`, `post_id`, `author_name`, `content`, `status`, `created_at`) VALUES
(1, 2, 'CyberGuest', '这个暗黑终端 × 毛玻璃的设计太酷了，跨页不断音的音乐条体验很丝滑！', 'approved', '2025-12-06 11:20:00'),
(2, 1, 'LinuxFan', '纯 PHP 零依赖还能自动备份到本地硬盘，免费主机福音。', 'approved', '2025-12-06 15:45:00');
