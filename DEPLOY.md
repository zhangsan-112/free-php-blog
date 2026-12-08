# Dark Cyber HUD 免费 PHP + MySQL 个人博客部署指南

本系统 100% 免费、零第三方付费依赖、零 Composer / Node 依赖，`htdocs/` 核心源码仅 **31 个文件**，专为 **vmHost / VistaPanel**（5GB 空间、单文件上传 8~10MB、无 SSH）免费虚拟主机打造，并配套 Windows 本地每月自动备份至 `E:\backup\websiteBackUp`。

---

## 第一步：在 vmHost / VistaPanel 创建 MySQL 数据库

1. 登录虚拟主机控制面板（VistaPanel），进入 **MySQL Databases**。
2. 新建一个数据库（例如 `epiz_xxxx_blog`），记下以下 4 项信息：
   - MySQL Host Name（如 `sqlxxx.byetcluster.com`）
   - Database Name
   - MySQL Username
   - MySQL Password
3. 点击面板中的 **phpMyAdmin**，选中刚建好的数据库，进入 **导入（Import）**，上传并执行 `htdocs/install.sql`。

---

## 第二步：生成高强度密钥并配置 `htdocs/config.php`

1. 在本地 Windows PowerShell 运行以下命令生成一个 64 位随机十六进制 `BACKUP_TOKEN`：
   ```powershell
   -join ((1..32) | ForEach-Object { '{0:x2}' -f (Get-Random -Maximum 256) })
   ```
2. 将 `htdocs/config.example.php` 复制为 `htdocs/config.php`（**切勿提交到公开 Git 仓库**）。
3. 在 `htdocs/config.php` 中填入真实的：
   - `db.host` / `db.name` / `db.user` / `db.pass`
   - `security.backup_token`（粘贴刚才生成的 64 位随机串）
   - `security.ip_salt`（任意随机字符串）

---

## 第三步：FTP 上传至虚拟主机 `htdocs/` 目录

1. 使用 FileZilla 等 FTP 工具连接你的免费主机，进入网站根目录 `htdocs/`。
2. **只上传本地 `htdocs/` 文件夹内的全部文件**（包括 `.htaccess` 与 `uploads/.htaccess`）。
3. **不要上传** `local_backup/` 目录与 `DEPLOY.md`。
4. 确认虚拟主机 `htdocs/uploads/` 及其子目录（`attachments` / `backgrounds` / `music`）具有可写权限（通常默认 `755` 即可）。

---

## 第四步：首次初始化管理员账号

> 为杜绝硬编码默认密码风险，`install.sql` 不会预置管理员账号。

1. 浏览器访问 `https://你的域名/admin.php`。
2. 首次打开会自动进入 `root@admin:~$ init_admin` 安全初始化界面：
   - **初始化密钥**：填入 `config.php` 中的 `backup_token`
   - 设置管理员用户名、昵称与密码（至少 8 位，后端采用 `password_hash` 加密存储）
3. 提交后自动进入管理后台，该初始化入口即永久锁定关闭。

---

## 第五步：配置 Windows 本地每月自动整站备份

1. 将 `local_backup/backup_config.example.json` 复制为 `local_backup/backup_config.json`：
   ```json
   {
     "site_url": "https://你的博客域名",
     "backup_endpoint": "/api/backup.php?action=export",
     "ack_endpoint": "/api/backup.php?action=verify_ack",
     "backup_token": "与服务端 config.php 完全一致的 64 位密钥",
     "backup_dir": "E:\\backup\\websiteBackUp",
     "keep_count": 12,
     "timeout_sec": 300,
     "report_status": true
   }
   ```
2. 手动试跑一次验证连通性与 ZIP 校验：
   ```powershell
   cd e:\local_server\free-php-blog\local_backup
   powershell -ExecutionPolicy Bypass -File .\run_backup.ps1
   ```
   成功后会在 `E:\backup\websiteBackUp` 生成 `blog_backup_yyyyMMdd_HHmmss.zip` 与 `backup.log`，同时线上后台 `[05] 空间监控与备份` 会显示 **校验成功 ✓**。
3. 注册每月 1 日凌晨 03:00 自动备份（已开启 `StartWhenAvailable`，若当天凌晨关机则下次开机联网后自动补跑）：
   ```powershell
   powershell -ExecutionPolicy Bypass -File .\install_monthly_task.ps1
   ```
   - 如需卸载计划任务：`powershell -ExecutionPolicy Bypass -File .\install_monthly_task.ps1 -Uninstall`

---

## 安全与 5GB 空间维护建议

- **大媒体优先用外部直链**：4K/1080P 动态视频背景与无损音乐建议使用外部 HTTPS 直链 URL（0 字节占用主机空间）；本地上传严格限制 `<= 8MB` 且经 `finfo` 校验真实 MIME。
- **定期清理孤儿附件**：在后台 `[05] 空间监控与备份` 查看 5GB 配额环形图与 Inodes 总数，一键清理文章删除后残留的未引用图片。
- **服务端零临时残留**：`api/backup.php` 导出整站 ZIP 时通过 `register_shutdown_function` 绑定强制销毁，即使下载中途断网也不会在主机留下临时压缩包。
