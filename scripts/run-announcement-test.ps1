# One-shot Lieferankündigung in the app's test email mode.
# Same as production cron: routes scheduled for tomorrow (Europe/Berlin).
# Test mode is the confirmationEmailMode setting (recipient is the test inbox).
$ErrorActionPreference = "Continue"
$Root = Split-Path -Parent $PSScriptRoot
$LogDir = Join-Path $Root ".dev-logs"
New-Item -ItemType Directory -Force -Path $LogDir | Out-Null
$Log = Join-Path $LogDir "announcement-cron.log"
$Php = "C:\Program Files\PHP\8.4\php.exe"
Set-Location (Join-Path $Root "backend")
$stamp = Get-Date -Format "yyyy-MM-dd HH:mm:ss"
"[$stamp] app:send-delivery-announcements (tomorrow)" | Tee-Object -FilePath $Log -Append
& $Php bin/console app:send-delivery-announcements *>&1 |
    Tee-Object -FilePath $Log -Append
exit $LASTEXITCODE
