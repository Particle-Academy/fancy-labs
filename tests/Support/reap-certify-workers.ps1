param([Parameter(Mandatory=$true)][string]$Root,[int]$PestParent,[string]$Wrappers)
$ErrorActionPreference='Stop'
trap {
 [Console]::Error.WriteLine($_.Exception.Message)
 [Console]::Error.WriteLine($_.ScriptStackTrace)
 exit 1
}
if($env:APP_ENV -ne 'testing'){throw 'Testing only.'}
$fixtureRoot=(Resolve-Path -LiteralPath $Root).ProviderPath.Replace('\','/').TrimEnd('/')
if($fixtureRoot -notmatch '/storage/framework/testing/(lab-certificates-[a-f0-9]{8}|certify-cleanup-[a-f0-9]{12})$'){throw 'Not a specific private certificate fixture.'}
$wrapperSet=@{}
foreach($value in ($Wrappers -split ',')){if($value -match '^[1-9][0-9]*$'){$wrapperSet[[int]$value]=$true}}
$seen=@{}
$empty=0
$until=[DateTime]::UtcNow.AddSeconds(10)
do {
 # A whole-machine inventory can take over a second under load. Give it a
 # bounded share of the existing deadline, never a new ten-second window.
 $remaining=[Math]::Floor(($until-[DateTime]::UtcNow).TotalSeconds)
 if($remaining -lt 1){break}
 [uint32]$querySeconds=[Math]::Min(4,$remaining)
 try{$all=@(Get-CimInstance Win32_Process -OperationTimeoutSec $querySeconds)}
 catch{
  if($seen.Count -eq 0){throw}
  # A failed follow-up cannot erase the last known survivors or authorize
  # deletion. Keep the query error and use the normal refusal report below.
  [Console]::Error.WriteLine($_.Exception.Message)
  break
 }
 if([DateTime]::UtcNow -ge $until){break}
 $byId=@{}
 foreach($entry in $all){$byId[[int]$entry.ProcessId]=$entry}
 # Never classify the controller, its wrappers, Pest or any ancestor as work.
 $excluded=@{}
 $walk=[int]$PID
 while($walk -gt 0 -and -not $excluded.ContainsKey($walk)){
  $excluded[$walk]=$true
  if($walk -eq $PestParent -or -not $byId.ContainsKey($walk)){break}
  $walk=[int]$byId[$walk].ParentProcessId
 }
 $excluded[$PestParent]=$true
 $owned=@{}
 foreach($entry in $all){
  $candidate=[int]$entry.ProcessId
  if($excluded.ContainsKey($candidate)){continue}
  $command=([string]$entry.CommandLine).Replace('\','/')
  if($command.IndexOf($fixtureRoot,[StringComparison]::OrdinalIgnoreCase) -ge 0 -or
      ($wrapperSet.ContainsKey($candidate) -and [int]$entry.ParentProcessId -eq $PestParent)){
   $owned[$candidate]=$entry
  }
 }
 do {
  $changed=$false
  foreach($entry in $all){
   $candidate=[int]$entry.ProcessId
   if(-not $excluded.ContainsKey($candidate) -and -not $owned.ContainsKey($candidate) -and $owned.ContainsKey([int]$entry.ParentProcessId)){
    $parent=$owned[[int]$entry.ParentProcessId]
    # A surviving child of an older process must not be attributed to a
    # fixture parent that later reused the old parent's PID.
    if($entry.CreationDate -is [DateTime] -and $parent.CreationDate -is [DateTime] -and
       $entry.CreationDate -ge $parent.CreationDate){
     $owned[$candidate]=$entry
     $changed=$true
    }
   }
  }
 } while($changed)
 if($owned.Count -eq 0){
  $empty++
  if($empty -ge 2){
   @{safe_to_delete=$true;seen=@($seen.Values);remaining=@()} | ConvertTo-Json -Depth 5 -Compress
   exit 0
  }
 } else {
  $empty=0
  foreach($candidate in @($owned.Keys)){
   $entry=$owned[$candidate]
   $seen[[string]$candidate]=@{pid=$candidate;parent=[int]$entry.ParentProcessId;name=[string]$entry.Name}
   $process=Get-Process -Id $candidate -ErrorAction SilentlyContinue
   if($null -ne $process -and $entry.CreationDate -is [DateTime]){
    # Revalidate birth before signalling: never kill a recycled, unrelated PID.
    try {$started=$process.StartTime} catch {continue}
    if($started -isnot [DateTime]){continue}
    $difference=[Math]::Abs(($started.ToUniversalTime()-$entry.CreationDate.ToUniversalTime()).Ticks)
    if($difference -le 10){Stop-Process -Id $candidate -Force -ErrorAction SilentlyContinue}
   }
  }
 }
 Start-Sleep -Milliseconds 100
} while([DateTime]::UtcNow -lt $until)
@{safe_to_delete=$false;seen=@($seen.Values);remaining=@($owned.Keys)} | ConvertTo-Json -Depth 5 -Compress
exit 1
