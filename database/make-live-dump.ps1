<#
.SYNOPSIS
  Builds database/mainframe-live.sql: the Mainframe database with every
  http://mainframe.local URL rewritten to the live site's address.

.DESCRIPTION
  Runs on the machine that has the Local site (Local by Flywheel), with the
  site started. It never changes the Local database:
    1. loads database/mainframe.sql into a temporary database (mf_live_build);
    2. rewrites the URLs there with WP-CLI's search-replace, which keeps
       WordPress's serialized data valid. Both forms are covered: plain
       http://mainframe.local and Elementor's JSON-escaped http:\/\/mainframe.local.
       Email addresses such as hello@mainframe.local are left alone;
    3. clears Elementor's rendered-widget cache (_elementor_element_cache),
       which can hold URLs escaped too many times for step 2 to match.
       Elementor rebuilds it from the rewritten page data;
    4. exports the result with mysqldump and drops the temporary database.
  The final check counts old URLs escaped any number of times, and fails
  the run if one is left.

.PARAMETER LiveUrl
  The live address, https only (ServerlessWP always serves over HTTPS),
  for example https://mainframe-store.vercel.app

.PARAMETER Refresh
  Re-export the Local database into database/mainframe.sql first, so changes
  made on the Local site since the last export are included.

.PARAMETER Collation
  Rewrites the tables' utf8mb4_unicode_520_ci collation, which some hosts do
  not support. For TiDB use utf8mb4_general_ci (what this repo's wp-config.php
  sets for TiDB). Not needed for MariaDB or MySQL, which support it.

.EXAMPLE
  .\database\make-live-dump.ps1 -LiveUrl https://mainframe-store.vercel.app

.EXAMPLE
  .\database\make-live-dump.ps1 -LiveUrl https://shop.example.com -Refresh -Collation utf8mb4_general_ci
#>
param(
	[Parameter(Mandatory = $true)] [string] $LiveUrl,
	[switch] $Refresh,
	[string] $Collation = ''
)
# 'Continue', not 'Stop': Windows PowerShell 5.1 turns any stderr line from a
# native program (mysql, php) into a fatal error. Exit codes are checked instead.
$ErrorActionPreference = 'Continue'

# --- Local site paths (Local by Flywheel, site "mainframe") ---
$SiteRoot = 'C:\Users\Dhoug\Local Sites\mainframe\app\public'
$RunDir   = 'C:\Users\Dhoug\AppData\Roaming\Local\run\Ox0wS2XnG'   # Local's per-site runtime folder
$MySqlBin = 'C:\Users\Dhoug\AppData\Roaming\Local\lightning-services\mysql-8.4.0+2\bin\win64\bin'
$PhpDir   = 'C:\Users\Dhoug\AppData\Roaming\Local\lightning-services\php-8.2.29+0\bin\win64'
$WpCli    = 'C:\Users\Dhoug\AppData\Local\Programs\Local\resources\extraResources\bin\wp-cli\wp-cli.phar'

$OldUrl   = 'http://mainframe.local'
$TempDb   = 'mf_live_build'
$Here     = Split-Path -Parent $MyInvocation.MyCommand.Path
$Source   = Join-Path $Here 'mainframe.sql'
$Output   = Join-Path $Here 'mainframe-live.sql'
$MyCnf    = Join-Path $RunDir 'conf\mysql\my.cnf'      # holds the current port and credentials
$DumpArgs = @('--single-transaction', '--quick', '--routines', '--triggers', '--hex-blob',
	'--default-character-set=utf8mb4', '--no-tablespaces', '--set-gtid-purged=OFF')

$LiveUrl = $LiveUrl.TrimEnd('/')
if ($LiveUrl -notmatch '^https://[a-z0-9.-]+(:[0-9]+)?$') {
	throw "LiveUrl must look like https://example.com (https, no path). Got: $LiveUrl"
}
foreach ($p in $MyCnf, (Join-Path $MySqlBin 'mysql.exe'), (Join-Path $PhpDir 'php.exe'), $WpCli) {
	if (-not (Test-Path $p)) { throw "Not found: $p. Is the Local site installed and started?" }
}
$mysql     = Join-Path $MySqlBin 'mysql.exe'
$mysqldump = Join-Path $MySqlBin 'mysqldump.exe'
$php       = Join-Path $PhpDir 'php.exe'

function Invoke-MySql([string[]] $MyArgs) {
	& $mysql "--defaults-file=$MyCnf" @MyArgs 2>&1 | Where-Object { "$_" -notmatch 'Using a password' }
	if ($LASTEXITCODE -ne 0) { throw "mysql failed: $MyArgs" }
}

if ($Refresh) {
	Write-Host "Re-exporting the Local database to $Source ..."
	& $mysqldump "--defaults-file=$MyCnf" @DumpArgs "--result-file=$Source" local 2>&1 | Where-Object { "$_" -notmatch 'Using a password' }
	if ($LASTEXITCODE -ne 0) { throw 'mysqldump of the Local database failed.' }
}
if (-not (Test-Path $Source)) { throw "Not found: $Source (run with -Refresh to create it)." }

Write-Host "Loading $Source into temporary database $TempDb ..."
Invoke-MySql @('-e', "DROP DATABASE IF EXISTS $TempDb; CREATE DATABASE $TempDb CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;")
try {
	Invoke-MySql @('--default-character-set=utf8mb4', $TempDb, '-e', "source $($Source -replace '\\', '/')")

	Write-Host "Rewriting $OldUrl to $LiveUrl ..."
	# Local's PHP setup, as in the site's .envrc: php.ini with the MySQL port, plus ImageMagick.
	$env:PHPRC = Join-Path $RunDir 'conf\php'
	$env:PATH = "$PhpDir\ImageMagick;$PhpDir;$env:PATH"
	$env:MAGICK_CODER_MODULE_PATH = "$PhpDir\ImageMagick\modules-Q16\coders"
	# One regex for both URL forms: http://mainframe.local and http:\/\/mainframe.local.
	$LiveHost = $LiveUrl -replace '^https://', ''
	Push-Location $SiteRoot
	try {
		# --exec points WP-CLI at the temporary database instead of the site's own
		# (PHP prints a harmless "Constant DB_NAME already defined" warning).
		# Plugins are not loaded, so WP-CLI skips Action Scheduler's stored schedule
		# objects ("uninitialized class" warning); they hold only timestamps, and the
		# check at the end fails the run if any old URL is left anywhere.
		$out = & $php $WpCli "--exec=define('DB_NAME','$TempDb');" search-replace 'http:(\\?/\\?/)mainframe\.local' ('https:${1}' + $LiveHost) `
			--regex "--regex-delimiter=#" --all-tables --skip-plugins --skip-themes --format=count 2>&1
		$code = $LASTEXITCODE
	} finally { Pop-Location }
	$skipped = @($out | Where-Object { "$_" -match 'uninitialized class' }).Count
	$out | Where-Object { "$_" -notmatch 'already defined|uninitialized class|^\s*$' } | ForEach-Object { Write-Host "  replacements: $_" }
	if ($skipped) { Write-Host "  ($skipped stored plugin objects skipped: schedules, shipping rates, log entries; no URLs in them)" }
	if ($code -ne 0) { throw 'WP-CLI search-replace failed.' }

	Write-Host "Clearing Elementor's rendered-widget cache ..."
	Invoke-MySql @($TempDb, '-e', "DELETE FROM wp_postmeta WHERE meta_key = '_elementor_element_cache';")

	Write-Host "Exporting to $Output ..."
	& $mysqldump "--defaults-file=$MyCnf" @DumpArgs "--result-file=$Output" $TempDb 2>&1 | Where-Object { "$_" -notmatch 'Using a password' }
	if ($LASTEXITCODE -ne 0) { throw 'mysqldump of the rewritten database failed.' }
} finally {
	Invoke-MySql @('-e', "DROP DATABASE IF EXISTS $TempDb;")
}

if ($Collation) {
	Write-Host "Changing collation utf8mb4_unicode_520_ci to $Collation ..."
	$sql = [IO.File]::ReadAllText($Output)
	[IO.File]::WriteAllText($Output, $sql.Replace('utf8mb4_unicode_520_ci', $Collation), (New-Object Text.UTF8Encoding($false)))
}

$text = [IO.File]::ReadAllText($Output)
# Any number of backslashes: the dump doubles them, and data can be escaped more than once.
$left = ([regex]::Matches($text, 'http:(\\*/\\*/)mainframe\.local')).Count
$new  = ([regex]::Matches($text, [regex]::Escape('https:') + '(\\*/\\*/)' + [regex]::Escape($LiveHost))).Count
Write-Host ''
Write-Host "Done: $Output"
Write-Host "  $new references to $LiveUrl; $left old URLs left (should be 0)."
if ($left -gt 0) { throw "$left old URLs are still in the output." }
