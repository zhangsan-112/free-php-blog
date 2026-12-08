<?php
declare(strict_types=1);

/**
 * 免费 PHP + MySQL 个人博客配置模板
 * 部署步骤：复制本文件为同目录 config.php，填入真实的数据库信息与高强度随机密钥。
 * 严禁将包含真实密钥的 config.php 提交至公开代码仓库！
 */
return [
    'db' => [
        'host'    => 'sqlxxx.byetcluster.com',          // vmHost / VistaPanel MySQL 主机地址
        'port'    => 3306,
        'name'    => 'epiz_xxxxxxxx_blog',              // 数据库名称
        'user'    => 'epiz_xxxxxxxx',                   // 数据库用户名
        'pass'    => 'REPLACE_WITH_YOUR_DB_PASSWORD',   // 数据库密码
        'charset' => 'utf8mb4',
    ],

    'security' => [
        // 至少 32 位高强度随机字符串（可用 PowerShell / openssl 生成），同时用于：
        // 1) Windows 本地定时备份脚本调用 api/backup.php 的鉴权
        // 2) 首次访问 admin.php 创建首个管理员账号的初始化口令
        'backup_token'          => 'REPLACE_WITH_64_CHAR_RANDOM_HEX_TOKEN',

        // 备份 ZIP 是否包含 config.php（默认 false，防止备份包意外泄露明文数据库密码）
        'backup_include_config' => false,

        'session_name'          => 'CYBERBLOG_SESSID',
        // 如果站点已启用 HTTPS 建议改为 true；自动检测亦可留 null
        'cookie_secure'         => null,
        // 用于评论者 IP 哈希防刷的随机盐值
        'ip_salt'               => 'REPLACE_WITH_RANDOM_SALT_STRING',
    ],

    'limits' => [
        // 免费主机总磁盘空间配额：5 GB
        'disk_quota_bytes'    => 5 * 1024 * 1024 * 1024,
        // 每月总流量配额（取决于所部署云主机套餐；0 = 不限流量 Unlimited，适配 vmHost V0_FreeHost；有限额主机可设为如 100 * 1024 * 1024 * 1024）
        'traffic_quota_bytes' => 0,
        // 每日请求命中上限参考（vmHost V0_FreeHost 为 50000 Daily Hits）
        'daily_hits_limit'    => 50000,
        // 免费主机单文件上传红线：8 MB
        'max_upload_bytes'    => 8 * 1024 * 1024,
        // 单次会话登录失败上限（15分钟内）
        'login_max_fails'     => 8,
    ],

    'site' => [
        'timezone' => 'Asia/Shanghai',
        'debug'    => false,
    ],
];
