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
    throw "Git user.name or user.email is not set. Run: git config --global user.name 'Your Name' and git config --global user.email 'you@example.com'"
}

$remotes = git remote 2>$null
if ([string]::IsNullOrWhiteSpace(($remotes -join ""))) {
    throw "No git remote configured. Run: git remote add origin https://github.com/OWNER/REPO.git"
}

$trackedEnv = git ls-files .env 2>$null
if ($LASTEXITCODE -eq 0 -and -not [string]::IsNullOrWhiteSpace(($trackedEnv -join ""))) {
    throw ".env is tracked in git. Remove it from index before pushing."
}

git status --short

$changes = git status --porcelain
if ([string]::IsNullOrWhiteSpace(($changes -join ""))) {
    Write-Host "No changes to commit." -ForegroundColor Yellow
    exit 0
}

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

$branch = (git rev-parse --abbrev-ref HEAD).Trim()
git push -u origin $branch
if ($LASTEXITCODE -ne 0) {
    throw "git push failed."
}

Write-Host "Git commit and push to origin/$branch completed successfully." -ForegroundColor Green