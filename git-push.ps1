param(
[string]$Message = ""
)

Set-StrictMode -Version Latest
$ErrorActionPreference = "Stop"

Set-Location -Path $PSScriptRoot

if (-not (Test-Path ".\.git")) {
throw "Git repository not found in $PSScriptRoot"
}

$gitName = git config --get user.name 2>$null
$gitEmail = git config --get user.email 2>$null
if ([string]::IsNullOrWhiteSpace(($gitName -join "")) -or [string]::IsNullOrWhiteSpace(($gitEmail -join ""))) {
throw "Git user.name or user.email is not set."
}

$remotes = git remote 2>$null
if ([string]::IsNullOrWhiteSpace(($remotes -join ""))) {
throw "No git remote configured."
}

$trackedEnv = git ls-files .env 2>$null
if ($LASTEXITCODE -eq 0 -and -not [string]::IsNullOrWhiteSpace(($trackedEnv -join ""))) {
throw ".env is tracked in git."
}

git status --short

$changes = git status --porcelain
if (-not [string]::IsNullOrWhiteSpace(($changes -join ""))) {
if ([string]::IsNullOrWhiteSpace($Message)) {
    $stamp = Get-Date -Format "yyyy-MM-dd HH:mm"
    $Message = "feat(line): flexible repair/login triggers and webhook reply ($stamp)"
}

git add -A
git reset -- .env 2>$null | Out-Null

git commit -m $Message
if ($LASTEXITCODE -ne 0) {
    throw "git commit failed."
}
}

$branch = (git rev-parse --abbrev-ref HEAD).Trim()
git push -u origin $branch
if ($LASTEXITCODE -ne 0) {
throw "git push failed."
}

Write-Host "Git push to origin/$branch completed successfully." -ForegroundColor Green