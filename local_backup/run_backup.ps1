<#
.SYNOPSIS
    从线上免费 PHP 博客拉取整站备份 ZIP，校验完整性并归档至本地（默认保留最近 12 份）。
.EXAMPLE
    powershell -ExecutionPolicy Bypass -File .\run_backup.ps1
#>
[CmdletBinding()]
param(
    [string]$ConfigPath = ''
)

$ErrorActionPreference = 'Stop'
if ([string]::IsNullOrWhiteSpace($ConfigPath)) {
    $scriptDir = if ($PSScriptRoot) { $PSScriptRoot } else { Split-Path -Parent $MyInvocation.MyCommand.Path }
    $ConfigPath = Join-Path $scriptDir 'backup_config.json'
}
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12

Add-Type -AssemblyName System.IO.Compression.FileSystem

function Write-BackupLog {
    param([string]$LogFile, [string]$Level, [string]$Message)
    $ts = Get-Date -Format 'yyyy-MM-dd HH:mm:ss'
    $line = "[$ts] [$Level] $Message"
    Write-Output $line
    if ($LogFile) {
        Add-Content -Path $LogFile -Value $line -Encoding UTF8
    }
}

if (-not (Test-Path -LiteralPath $ConfigPath)) {
    throw "未找到配置文件: $ConfigPath 。请先复制 backup_config.example.json 为 backup_config.json 并填入真实信息。"
}

$cfg = Get-Content -LiteralPath $ConfigPath -Raw -Encoding UTF8 | ConvertFrom-Json
$siteUrl = ([string]$cfg.site_url).TrimEnd('/')
$exportEndpoint = if ($cfg.backup_endpoint) { [string]$cfg.backup_endpoint } else { '/api/backup.php?action=export' }
$ackEndpoint = if ($cfg.ack_endpoint) { [string]$cfg.ack_endpoint } else { '/api/backup.php?action=verify_ack' }
$token = ([string]$cfg.backup_token).Trim()
$backupDir = if ($cfg.backup_dir) { [string]$cfg.backup_dir } else { 'E:\backup\websiteBackUp' }
$keepCount = if ($cfg.keep_count -and [int]$cfg.keep_count -gt 0) { [int]$cfg.keep_count } else { 12 }
$timeoutSec = if ($cfg.timeout_sec -and [int]$cfg.timeout_sec -gt 0) { [int]$cfg.timeout_sec } else { 300 }
$reportStatus = if ($null -ne $cfg.report_status) { [bool]$cfg.report_status } else { $true }

if ([string]::IsNullOrWhiteSpace($siteUrl)) {
    throw "backup_config.json 中 site_url 不能为空。"
}
if ([string]::IsNullOrWhiteSpace($token) -or $token.Length -lt 24 -or $token -like '*REPLACE_WITH_*') {
    throw "backup_config.json 中 backup_token 无效，请填写与服务端 config.php 一致的高强度随机密钥（至少24位）。"
}

if (-not (Test-Path -LiteralPath $backupDir)) {
    New-Item -ItemType Directory -Path $backupDir -Force | Out-Null
}
$logFile = Join-Path $backupDir 'backup.log'
$stamp = Get-Date -Format 'yyyyMMdd_HHmmss'
$finalName = "blog_backup_$stamp.zip"
$finalPath = Join-Path $backupDir $finalName
$tempPartPath = Join-Path $backupDir "$finalName.part"

$downloadUrl = $siteUrl + $exportEndpoint
$ackUrl = $siteUrl + $ackEndpoint

Write-BackupLog -LogFile $logFile -Level 'INFO' -Message "开始执行整站备份任务: $downloadUrl"

$serverLogId = 0
$serverSha256 = ''

try {
    # 使用 HttpWebRequest 流式下载，避免大文件占满内存并可读取响应头
    $req = [System.Net.HttpWebRequest]::Create($downloadUrl)
    $req.Method = 'GET'
    $req.Timeout = $timeoutSec * 1000
    $req.ReadWriteTimeout = $timeoutSec * 1000
    $req.UserAgent = 'FreePhpBlog-WindowsBackup/1.0'
    $req.Headers.Add('X-Backup-Token', $token)
    $req.Headers.Add('Authorization', "Bearer $token")

    $resp = $req.GetResponse()
    try {
        if ($resp.Headers['X-Backup-Log-Id']) {
            [void][int]::TryParse($resp.Headers['X-Backup-Log-Id'], [ref]$serverLogId)
        }
        if ($resp.Headers['X-Backup-Sha256']) {
            $serverSha256 = ([string]$resp.Headers['X-Backup-Sha256']).Trim().ToLowerInvariant()
        }

        $respStream = $resp.GetResponseStream()
        $fileStream = [System.IO.File]::Create($tempPartPath)
        try {
            $buffer = New-Object byte[] 65536
            while (($read = $respStream.Read($buffer, 0, $buffer.Length)) -gt 0) {
                $fileStream.Write($buffer, 0, $read)
            }
        } finally {
            $fileStream.Close()
            $respStream.Close()
        }
    } finally {
        $resp.Close()
    }

    if (-not (Test-Path -LiteralPath $tempPartPath)) {
        throw "下载未生成临时文件。"
    }

    $fileInfo = Get-Item -LiteralPath $tempPartPath
    if ($fileInfo.Length -le 0) {
        throw "下载到的备份文件为空（0 字节）。"
    }

    # 校验 SHA-256（若服务端下发）
    $localSha256 = (Get-FileHash -LiteralPath $tempPartPath -Algorithm SHA256).Hash.ToLowerInvariant()
    if ($serverSha256 -and $serverSha256 -ne $localSha256) {
        throw "SHA-256 校验不一致！期望=$serverSha256 实际=$localSha256"
    }

    # 校验 ZIP 结构完整性及必含 database.sql
    $hasDbSql = $false
    $entryCount = 0
    $zipArchive = [System.IO.Compression.ZipFile]::OpenRead($tempPartPath)
    try {
        $entryCount = $zipArchive.Entries.Count
        foreach ($entry in $zipArchive.Entries) {
            if ($entry.FullName -eq 'database.sql' -and $entry.Length -gt 0) {
                $hasDbSql = $true
            }
        }
    } finally {
        $zipArchive.Dispose()
    }

    if ($entryCount -lt 2 -or -not $hasDbSql) {
        throw "ZIP 结构校验未通过：条目数=$entryCount，包含有效 database.sql=$hasDbSql"
    }

    Move-Item -LiteralPath $tempPartPath -Destination $finalPath -Force
    $sizeMB = [math]::Round($fileInfo.Length / 1MB, 2)
    Write-BackupLog -LogFile $logFile -Level 'OK' -Message "备份校验成功: $finalName ($sizeMB MB, $entryCount 个条目, SHA256=$($localSha256.Substring(0,12))...)"

    # 清理超出保留份数的历史归档（默认保留最近 12 份）
    $allBackups = Get-ChildItem -LiteralPath $backupDir -Filter 'blog_backup_*.zip' -File | Sort-Object LastWriteTime -Descending
    if ($allBackups.Count -gt $keepCount) {
        $toRemove = $allBackups | Select-Object -Skip $keepCount
        foreach ($old in $toRemove) {
            Remove-Item -LiteralPath $old.FullName -Force -ErrorAction SilentlyContinue
            Write-BackupLog -LogFile $logFile -Level 'INFO' -Message "滚动清理过期备份: $($old.Name)"
        }
    }

    # 回写线上后台 [05] 自动备份状态为「校验成功」
    if ($reportStatus) {
        try {
            $ackPayload = @{
                backup_id = $serverLogId
                filename  = $finalName
                file_size = $fileInfo.Length
                sha256    = $localSha256
                status    = 'verified'
                note      = "Windows 本地校验成功 ($entryCount 个条目)"
            } | ConvertTo-Json -Compress

            $ackHeaders = @{
                'X-Backup-Token' = $token
                'Authorization'  = "Bearer $token"
            }
            $ackBytes = [System.Text.Encoding]::UTF8.GetBytes($ackPayload)
            Invoke-RestMethod -Uri $ackUrl -Method Post -Headers $ackHeaders -ContentType 'application/json; charset=utf-8' -Body $ackBytes -TimeoutSec 30 | Out-Null
            Write-BackupLog -LogFile $logFile -Level 'INFO' -Message "已同步校验成功状态至线上后台"
        } catch {
            Write-BackupLog -LogFile $logFile -Level 'WARN' -Message "本地备份已成功，但回写线上状态失败: $($_.Exception.Message)"
        }
    }
} catch {
    if (Test-Path -LiteralPath $tempPartPath) {
        Remove-Item -LiteralPath $tempPartPath -Force -ErrorAction SilentlyContinue
    }
    Write-BackupLog -LogFile $logFile -Level 'ERROR' -Message "备份失败: $($_.Exception.Message)"
    exit 1
}
