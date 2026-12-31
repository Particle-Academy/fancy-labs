# Turns the scans into 300 dpi grey pages with what Windows itself brings: its PDF reader and its picture library.
param([string]$Raw = "out/raw", [string]$Out = "out/pages")
$ErrorActionPreference = "Stop"
Add-Type -AssemblyName System.Drawing
Add-Type -AssemblyName System.Runtime.WindowsRuntime
[void][Windows.Data.Pdf.PdfDocument, Windows.Data.Pdf, ContentType = WindowsRuntime]
[void][Windows.Storage.StorageFile, Windows.Storage, ContentType = WindowsRuntime]
[void][Windows.Storage.Streams.InMemoryRandomAccessStream, Windows.Storage.Streams, ContentType = WindowsRuntime]
Add-Type -ReferencedAssemblies System.Drawing -TypeDefinition @"
using System; using System.Drawing; using System.Drawing.Imaging; using System.IO; using System.Runtime.InteropServices; using System.Text;
public static class Pgm {
  public static string Save(Stream s, string path) {
    using (var src = new Bitmap(s)) using (var b = new Bitmap(src.Width, src.Height, PixelFormat.Format24bppRgb)) {
      using (var g = Graphics.FromImage(b)) { g.Clear(Color.White); g.InterpolationMode = System.Drawing.Drawing2D.InterpolationMode.NearestNeighbor; g.PixelOffsetMode = System.Drawing.Drawing2D.PixelOffsetMode.Half; g.DrawImage(src, new Rectangle(0, 0, b.Width, b.Height), 0, 0, src.Width, src.Height, GraphicsUnit.Pixel); }
      var d = b.LockBits(new Rectangle(0, 0, b.Width, b.Height), ImageLockMode.ReadOnly, PixelFormat.Format24bppRgb);
      var row = new byte[d.Stride]; var o = new byte[b.Width * b.Height];
      for (int y = 0; y < b.Height; y++) { Marshal.Copy(IntPtr.Add(d.Scan0, y * d.Stride), row, 0, d.Stride);
        for (int x = 0; x < b.Width; x++) o[y * b.Width + x] = (byte)((row[x * 3] * 29 + row[x * 3 + 1] * 150 + row[x * 3 + 2] * 77 + 128) >> 8); }
      b.UnlockBits(d);
      using (var f = File.Create(path)) { var h = Encoding.ASCII.GetBytes("P5\n" + b.Width + " " + b.Height + "\n255\n"); f.Write(h, 0, h.Length); f.Write(o, 0, o.Length); }
      return b.Width + "x" + b.Height + " " + src.HorizontalResolution + " dpi";
    } } }
"@
$ext = [System.WindowsRuntimeSystemExtensions].GetMethods()
$op = ($ext | Where-Object { $_.Name -eq "AsTask" -and $_.GetParameters().Count -eq 1 -and $_.GetParameters()[0].ParameterType.Name -eq "IAsyncOperation``1" })[0]
$act = ($ext | Where-Object { $_.Name -eq "AsTask" -and $_.GetParameters().Count -eq 1 -and $_.GetParameters()[0].ParameterType.Name -eq "IAsyncAction" })[0]
function Wait-Result($t, [Type]$r) { $k = $op.MakeGenericMethod($r).Invoke($null, @($t)); $k.Wait(); $k.Result }
New-Item -ItemType Directory -Force $Out | Out-Null
$Out = (Resolve-Path $Out).Path
$pages = Import-Csv real/candidates.csv
foreach ($doc in ($pages | Group-Object { $_.page -replace "-p[0-9]+$", "" })) {
  $f = (Get-ChildItem "$Raw/scan/$($doc.Name).*")[0]
  $h = New-Object byte[] 4; $s = [IO.File]::OpenRead($f.FullName); [void]$s.Read($h, 0, 4); $s.Close()
  if ([Text.Encoding]::ASCII.GetString($h) -ne "%PDF") {
    $s = [IO.File]::OpenRead($f.FullName)
    Write-Output "$($doc.Group[0].page) $([Pgm]::Save($s, "$Out/$($doc.Group[0].page)-300.pgm"))"
    $s.Close(); continue
  }
  $copy = Join-Path (Resolve-Path $Raw).Path "$($doc.Name).pdf"; Copy-Item -LiteralPath $f.FullName $copy
  $file = Wait-Result ([Windows.Storage.StorageFile]::GetFileFromPathAsync($copy)) ([Windows.Storage.StorageFile])
  $pdf = Wait-Result ([Windows.Data.Pdf.PdfDocument]::LoadFromFileAsync($file)) ([Windows.Data.Pdf.PdfDocument])
  foreach ($p in $doc.Group) {
    $n = [int]($p.page -replace "^.*-p", "")
    $page = $pdf.GetPage($n - 1)
    $o = New-Object Windows.Data.Pdf.PdfPageRenderOptions
    # Page sizes come in 96ths of an inch.
    $o.DestinationWidth = [uint32][Math]::Round($page.Size.Width / 96 * 300)
    $o.DestinationHeight = [uint32][Math]::Round($page.Size.Height / 96 * 300)
    $m = New-Object Windows.Storage.Streams.InMemoryRandomAccessStream
    $act.Invoke($null, @($page.RenderToStreamAsync($m, $o))).Wait()
    Write-Output "$($p.page) $([Pgm]::Save([System.IO.WindowsRuntimeStreamExtensions]::AsStream($m), "$Out/$($p.page)-300.pgm"))"
    $page.Dispose()
  }
}
