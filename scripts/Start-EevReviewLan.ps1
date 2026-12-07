[CmdletBinding()]
param(
    [string]$InterfaceAlias = 'Wi-Fi',
    [switch]$TrustRootHere,
    [switch]$OpenLanFirewall,
    [switch]$RestartReviewServices
)

$ErrorActionPreference = 'Stop'
$repositoryPath = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
$reviewRoot = Join-Path $env:LOCALAPPDATA 'EEV-Workforce-Review-MySQL-8.4.13'
$secretRoot = Join-Path $reviewRoot 'secrets'
$tlsRoot = Join-Path $reviewRoot 'lan-tls'
$startReview = Join-Path $secretRoot 'Start-EevReviewApp.ps1'
$port = 5175

if (!(Test-Path -LiteralPath $startReview -PathType Leaf)) { throw 'The private local review launcher is missing.' }
$network = Get-NetIPConfiguration -InterfaceAlias $InterfaceAlias -ErrorAction Stop | Where-Object { $_.NetAdapter.Status -eq 'Up' -and $_.IPv4Address } | Select-Object -First 1
if (!$network) { throw "No active IPv4 address found on $InterfaceAlias." }
$address = [Net.IPAddress]::Parse($network.IPv4Address.IPAddress)
$bytes = $address.GetAddressBytes()
$private = ($bytes[0] -eq 10) -or ($bytes[0] -eq 172 -and $bytes[1] -ge 16 -and $bytes[1] -le 31) -or ($bytes[0] -eq 192 -and $bytes[1] -eq 168)
if (!$private) { throw 'LAN review mode only accepts a private RFC1918 IPv4 address.' }
$prefix = [int]$network.IPv4Address.PrefixLength
$mask = [uint32]::MaxValue -shl (32 - $prefix)
$ipValue = ([uint32]$bytes[0] -shl 24) -bor ([uint32]$bytes[1] -shl 16) -bor ([uint32]$bytes[2] -shl 8) -bor [uint32]$bytes[3]
$networkValue = $ipValue -band $mask
$remoteCidr = '{0}.{1}.{2}.{3}/{4}' -f (($networkValue -shr 24) -band 255), (($networkValue -shr 16) -band 255), (($networkValue -shr 8) -band 255), ($networkValue -band 255), $prefix

New-Item -ItemType Directory -Path $tlsRoot -Force | Out-Null
$caSubject = 'CN=EEV Local Review Wi-Fi Test Root'
$ca = Get-ChildItem Cert:\CurrentUser\My | Where-Object { $_.Subject -eq $caSubject -and $_.NotAfter -gt (Get-Date).AddDays(2) -and $_.HasPrivateKey } | Select-Object -First 1
if (!$ca) {
    $ca = New-SelfSignedCertificate -Type Custom -Subject $caSubject -KeyAlgorithm RSA -KeyLength 3072 -HashAlgorithm SHA256 `
        -KeyUsageProperty Sign -KeyUsage CertSign, CRLSign -KeyExportPolicy NonExportable `
        -TextExtension @('2.5.29.19={critical}{text}CA=true') -CertStoreLocation Cert:\CurrentUser\My -NotAfter (Get-Date).AddDays(14)
}
$leafSubject = "CN=$($address.IPAddressToString)"
$leaf = Get-ChildItem Cert:\CurrentUser\My | Where-Object { $_.Subject -eq $leafSubject -and $_.NotAfter -gt (Get-Date).AddDays(1) -and $_.HasPrivateKey } | Select-Object -First 1
if (!$leaf) {
    $leaf = New-SelfSignedCertificate -Type Custom -Subject $leafSubject -Signer $ca -KeyAlgorithm RSA -KeyLength 2048 -HashAlgorithm SHA256 `
        -KeyUsageProperty All -KeyUsage DigitalSignature, KeyEncipherment -KeyExportPolicy Exportable `
        -TextExtension @("2.5.29.17={text}IPAddress=$($address.IPAddressToString)&DNS=localhost", '2.5.29.37={text}1.3.6.1.5.5.7.3.1', '2.5.29.19={critical}{text}CA=false') `
        -CertStoreLocation Cert:\CurrentUser\My -NotAfter (Get-Date).AddDays(14)
}
$pfxPath = Join-Path $tlsRoot 'review-server.pfx'
$passPath = Join-Path $tlsRoot 'review-server.pass.dpapi'
$caPath = Join-Path $tlsRoot 'review-root.cer'
if (!(Test-Path $passPath)) {
    $pass = [Convert]::ToHexString([Security.Cryptography.RandomNumberGenerator]::GetBytes(32))
    $securePass = ConvertTo-SecureString $pass -AsPlainText -Force
    $protectedPass = ConvertFrom-SecureString $securePass
    [IO.File]::WriteAllText($passPath, $protectedPass, [Text.Encoding]::ASCII)
} else {
    $securePass = ConvertTo-SecureString ([IO.File]::ReadAllText($passPath))
    $ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($securePass)
    try { $pass = [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr) }
}
$pfxPassword = ConvertTo-SecureString $pass -AsPlainText -Force
Export-PfxCertificate -Cert $leaf -FilePath $pfxPath -Password $pfxPassword -ChainOption EndEntityCertOnly -Force | Out-Null
Export-Certificate -Cert $ca -FilePath $caPath -Type CERT -Force | Out-Null
$distributionCert = Join-Path $repositoryPath 'desktop\dist\EEV-Workforce-Review-LAN-Root.cer'
Copy-Item -LiteralPath $caPath -Destination $distributionCert -Force

if ($TrustRootHere) {
    $rootStore = [System.Security.Cryptography.X509Certificates.X509Store]::new('Root', 'CurrentUser')
    $rootStore.Open('ReadWrite')
    try { $rootStore.Add($ca) } finally { $rootStore.Close() }
}

$ruleName = "EEV Workforce local review HTTPS $remoteCidr"
if ($OpenLanFirewall -and !(Get-NetFirewallRule -DisplayName $ruleName -ErrorAction SilentlyContinue)) {
    $nodePath = (Get-Command node.exe -ErrorAction Stop).Source
    New-NetFirewallRule -DisplayName $ruleName -Direction Inbound -Action Allow -Protocol TCP -LocalPort $port `
        -RemoteAddress $remoteCidr -Profile Public -Program $nodePath -Description 'Temporary EEV review portal, limited to this Wi-Fi subnet.' | Out-Null
}

$origin = "https://$($address.IPAddressToString):$port"
$listener = Get-NetTCPConnection -State Listen -LocalPort $port -ErrorAction SilentlyContinue
if ($listener) {
    if (!$RestartReviewServices) { throw 'Port 5175 is in use. Pass -RestartReviewServices to restart the existing local review server.' }
    $npmProcesses = Get-CimInstance Win32_Process | Where-Object { $_.CommandLine -match 'vite.*--port 5175|npm-cli\.js.*--port 5175' }
    foreach ($process in $npmProcesses) { Stop-Process -Id $process.ProcessId -Force -ErrorAction SilentlyContinue }
    $serveProcesses = Get-CimInstance Win32_Process | Where-Object { $_.Name -eq 'php.exe' -and $_.CommandLine -match 'artisan serve --host=127\.0\.0\.1 --port=8001' }
    foreach ($process in $serveProcesses) { Stop-Process -Id $process.ProcessId -Force -ErrorAction SilentlyContinue }
    Start-Sleep -Seconds 2
}

$env:EEV_REVIEW_PUBLIC_ORIGIN = $origin
$env:EEV_REVIEW_LAN_BIND = 'true'
$env:EEV_REVIEW_LAN_HOST = $address.IPAddressToString
$env:EEV_VITE_HTTPS_PFX_PATH = $pfxPath
$env:EEV_VITE_HTTPS_PFX_PASSPHRASE = $pass
$env:EEV_API_BASE_URL = $origin
$env:EEV_DESKTOP_BUILD_MODE = 'review'
& $startReview -RepositoryPath $repositoryPath
if ($LASTEXITCODE -ne 0) { throw 'Review application failed to start in LAN HTTPS mode.' }

[pscustomobject]@{
    Portal = $origin
    Api = "$origin/api"
    WifiSubnet = $remoteCidr
    RootCertificate = $distributionCert
    RootTrustedOnThisDevice = [bool]$TrustRootHere
    FirewallRuleCreated = [bool]$OpenLanFirewall
    CloudflareOrPublicTunnel = 'Not used'
    NextStep = 'Install the public root certificate on every test device before opening the HTTPS portal or Electron app.'
}
