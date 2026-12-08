<#
.SYNOPSIS
    向 Windows 任务计划程序注册每月 1 日凌晨 03:00 自动备份博客任务（开启 StartWhenAvailable 关机错过自动补跑）。
.EXAMPLE
    powershell -ExecutionPolicy Bypass -File .\install_monthly_task.ps1
    powershell -ExecutionPolicy Bypass -File .\install_monthly_task.ps1 -RunNow
    powershell -ExecutionPolicy Bypass -File .\install_monthly_task.ps1 -Uninstall
#>
[CmdletBinding()]
param(
    [string]$TaskName = 'FreePhpBlogMonthlyBackup',
    [switch]$Uninstall,
    [switch]$RunNow
)

$ErrorActionPreference = 'Stop'

if ($Uninstall) {
    $existing = Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue
    if ($existing) {
        Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false
        Write-Host "[OK] 已卸载计划任务: $TaskName" -ForegroundColor Green
    } else {
        Write-Host "[INFO] 未找到计划任务: $TaskName" -ForegroundColor Yellow
    }
    exit 0
}

$scriptPath = (Resolve-Path (Join-Path $PSScriptRoot 'run_backup.ps1')).Path
$configPath = Join-Path $PSScriptRoot 'backup_config.json'
if (-not (Test-Path -LiteralPath $configPath)) {
    Write-Warning "尚未检测到 $configPath 。请先复制 backup_config.example.json 为 backup_config.json 并填写线上域名与 BACKUP_TOKEN。"
}

$currentUser = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
$startBoundary = (Get-Date -Day 1 -Hour 3 -Minute 0 -Second 0).ToString('yyyy-MM-ddTHH:mm:ss')
$xmlEscScript = [System.Security.SecurityElement]::Escape($scriptPath)
$xmlEscWorkDir = [System.Security.SecurityElement]::Escape($PSScriptRoot)
$xmlEscUser = [System.Security.SecurityElement]::Escape($currentUser)

$taskXml = @"
<?xml version="1.0" encoding="UTF-16"?>
<Task version="1.4" xmlns="http://schemas.microsoft.com/windows/2004/02/mit/task">
  <RegistrationInfo>
    <Description>每月 1 日凌晨 03:00 自动从免费 PHP 博客拉取整站快照 ZIP 并校验归档至 E:\backup\websiteBackUp（支持关机错过开机自动补跑）。</Description>
  </RegistrationInfo>
  <Triggers>
    <CalendarTrigger>
      <StartBoundary>$startBoundary</StartBoundary>
      <Enabled>true</Enabled>
      <ScheduleByMonth>
        <DaysOfMonth>
          <Day>1</Day>
        </DaysOfMonth>
        <Months>
          <January />
          <February />
          <March />
          <April />
          <May />
          <June />
          <July />
          <August />
          <September />
          <October />
          <November />
          <December />
        </Months>
      </ScheduleByMonth>
    </CalendarTrigger>
  </Triggers>
  <Principals>
    <Principal id="Author">
      <UserId>$xmlEscUser</UserId>
      <LogonType>InteractiveToken</LogonType>
      <RunLevel>LeastPrivilege</RunLevel>
    </Principal>
  </Principals>
  <Settings>
    <MultipleInstancesPolicy>IgnoreNew</MultipleInstancesPolicy>
    <DisallowStartIfOnBatteries>false</DisallowStartIfOnBatteries>
    <StopIfGoingOnBatteries>false</StopIfGoingOnBatteries>
    <AllowHardTerminate>true</AllowHardTerminate>
    <StartWhenAvailable>true</StartWhenAvailable>
    <RunOnlyIfNetworkAvailable>true</RunOnlyIfNetworkAvailable>
    <AllowStartOnDemand>true</AllowStartOnDemand>
    <Enabled>true</Enabled>
    <Hidden>false</Hidden>
    <ExecutionTimeLimit>PT1H</ExecutionTimeLimit>
    <Priority>7</Priority>
  </Settings>
  <Actions Context="Author">
    <Exec>
      <Command>powershell.exe</Command>
      <Arguments>-NoProfile -NonInteractive -WindowStyle Hidden -ExecutionPolicy Bypass -File "$xmlEscScript"</Arguments>
      <WorkingDirectory>$xmlEscWorkDir</WorkingDirectory>
    </Exec>
  </Actions>
</Task>
"@

Register-ScheduledTask -TaskName $TaskName -Xml $taskXml -Force | Out-Null

Write-Host "[OK] 已成功注册 Windows 每月自动备份计划任务: $TaskName" -ForegroundColor Green
Write-Host "     触发时间: 每月 1 日 03:00（已开启 StartWhenAvailable，关机错过开机自动补跑）"
Write-Host "     执行脚本: $scriptPath"

if ($RunNow) {
    Write-Host "[INFO] 正在立即触发一次测试运行..." -ForegroundColor Cyan
    Start-ScheduledTask -TaskName $TaskName
}
