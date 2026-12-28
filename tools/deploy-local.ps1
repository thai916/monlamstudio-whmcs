# Mirrors the source tree into the LOCAL WHMCS (never touches anything else). Uses robocopy /MIR on the suite dir only.
param([string]$Whmcs = 'D:\Laragon\www\whmcs8')
$src = Join-Path (Split-Path $PSScriptRoot -Parent) 'modules\addons\monlam_studio_whmcs'
$dst = Join-Path $Whmcs 'modules\addons\monlam_studio_whmcs'
robocopy $src $dst /MIR /NFL /NDL /NJH /NJS /NP | Out-Null
if ($LASTEXITCODE -ge 8) { throw "robocopy failed ($LASTEXITCODE)" }
Write-Host "Deployed to $dst"
# Former folder (up to 0.4.0): put the forwarding stubs over its entry files, if it is there.
$old = Join-Path $Whmcs 'modules\addons\monlam_whmcssuite'
if (Test-Path $old) { Copy-Item (Join-Path (Split-Path $PSScriptRoot -Parent) 'modules\addons\monlam_whmcssuite\*') $old -Force }
