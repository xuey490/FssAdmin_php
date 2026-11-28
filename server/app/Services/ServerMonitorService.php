<?php

declare(strict_types=1);

namespace App\Services;

class ServerMonitorService
{
    /**
     * 同一请求内复用 Windows 采集结果，避免多次拉起 PowerShell。
     *
     * @var array{
     *     total_bytes: int,
     *     free_bytes: int,
     *     disks: list<array<string, mixed>>,
     *     cpu: array<string, mixed>
     * }|null
     */
    private ?array $windowsSnapshot = null;

    /**
     * 获取完整服务器信息
     *
     * @return array<array-key, mixed>
     */
    public function getServerInfo(): array
    {
        try {
            return [
                'memory' => $this->getMemoryInfo(),
                'phpEnv' => $this->getPhpEnvInfo(),
                'disk'   => $this->getDiskInfo(),
                'cpu'    => $this->getCpuInfo(),
            ];
        } catch (\Throwable) {
            return [
                'memory' => $this->memoryFromPhpProcess(),
                'phpEnv' => $this->getPhpEnvInfo(),
                'disk'   => $this->disksFromInstallPath(),
                'cpu'    => $this->cpuFromPhp(),
            ];
        }
    }

    /**
     * 获取完整监控信息（内存 + PHP环境 + 磁盘 + 缓存）
     *
     * @return array<array-key, mixed>
     */
    public function getFullInfo(): array
    {
        return array_merge($this->getServerInfo(), [
            'cache' => $this->getCacheInfo(),
        ]);
    }

    /**
     * 获取缓存信息（OPcache）
     *
     * @return array<array-key, mixed>
     */
    public function getCacheInfo(): array
    {
        $opcache = [];
        if (function_exists('opcache_get_status')) {
            $status = opcache_get_status(false) ?: [];
            $config = opcache_get_configuration()['directives'] ?? [];
            $mem    = $status['memory_usage'] ?? [];
            $used   = ($mem['used_memory'] ?? 0) + ($mem['wasted_memory'] ?? 0);
            $free   = $mem['free_memory'] ?? 0;
            $opcache = [
                'enabled'        => $status['opcache_enabled'] ?? false,
                'memory_used'    => $this->formatBytes($used),
                'memory_free'    => $this->formatBytes($free),
                'memory_total'   => $this->formatBytes($used + $free),
                'hit_rate'       => round($status['opcache_statistics']['opcache_hit_rate'] ?? 0, 2) . '%',
                'cached_scripts' => $status['opcache_statistics']['num_cached_scripts'] ?? 0,
                'max_files'      => $config['opcache.max_accelerated_files'] ?? 0,
            ];
        }
        return ['opcache' => $opcache, 'php_version' => PHP_VERSION];
    }

    /**
     * 获取 PHP 信息
     *
     * @return array<array-key, mixed>
     */
    public function getPhpInfo(): array
    {
        return $this->getPhpEnvInfo();
    }

    /**
     * 清理缓存（OPcache + stat cache）
     *
     * @return array<array-key, mixed>
     */
    public function clearCache(): array
    {
        $results = [];

        if (function_exists('opcache_reset')) {
            $results['opcache'] = opcache_reset();
        }
        clearstatcache(true);
        $results['stat_cache'] = true;
        return ['cleared' => $results, 'message' => '缓存已清理'];
    }

    /**
     * 内存信息
     *
     * @return array<array-key, mixed>
     */
    public function getMemoryInfo(): array
    {
        if ($this->canUseProcFs()) {
            return $this->memoryFromProc();
        }
        if ($this->allowWindowsShell()) {
            $snap = $this->windowsSnapshot();
            return $this->formatMemory($snap['total_bytes'], $snap['free_bytes']);
        }

        return $this->memoryFromPhpProcess();
    }

    /**
     * PHP 及环境信息
     *
     * @return array<string, mixed>
     */
    public function getPhpEnvInfo(): array
    {
        $extensions = get_loaded_extensions();
        sort($extensions);

        return [
            'php_version'         => PHP_VERSION,
            'os'                  => PHP_OS . ' ' . php_uname('r'),
            'project_path'        => defined('BASE_PATH') ? BASE_PATH : (string) getcwd(),
            'memory_limit'        => ini_get('memory_limit'),
            'max_execution_time'  => ini_get('max_execution_time'),
            'error_reporting'     => $this->errorReportingToString((int) ini_get('error_reporting')),
            'display_errors'      => ini_get('display_errors') ? 'On' : 'Off',
            'upload_max_filesize' => ini_get('upload_max_filesize'),
            'post_max_size'       => ini_get('post_max_size'),
            'extension_dir'       => ini_get('extension_dir'),
            'loaded_extensions'   => implode(', ', $extensions),
        ];
    }

    /**
     * 磁盘分区信息
     *
     * @return list<array<string, mixed>>
     */
    public function getDiskInfo(): array
    {
        if ($this->allowWindowsShell()) {
            return $this->windowsSnapshot()['disks'];
        }

        if (!$this->isSwooleRuntime()) {
            $disks = $this->disksFromDf();
            if ($disks !== []) {
                return $disks;
            }
        }

        return $this->disksFromInstallPath();
    }

    /**
     * 获取 CPU 信息
     *
     * @return array<string, mixed>
     */
    public function getCpuInfo(): array
    {
        if (is_readable('/proc/cpuinfo')) {
            return $this->getLinuxCpuInfo();
        }
        if ($this->allowWindowsShell()) {
            return $this->windowsSnapshot()['cpu'];
        }

        return $this->cpuFromPhp();
    }

    private function isSwooleRuntime(): bool
    {
        return defined('SWOOLE_ENV');
    }

    /**
     * swoole-cli（含 Cygwin）里禁止 cscript/powershell：会阻塞或打崩 Worker。
     */
    private function allowWindowsShell(): bool
    {
        return PHP_OS_FAMILY === 'Windows' && !$this->isSwooleRuntime();
    }

    private function canUseProcFs(): bool
    {
        return is_readable('/proc/meminfo');
    }

    /**
     * @return array<array-key, mixed>
     */
    private function memoryFromProc(): array
    {
        $kb = $this->parseProcMeminfoKb((string) file_get_contents('/proc/meminfo'));
        $totalKb = $kb['MemTotal'] ?? 0;
        $availKb = $kb['MemAvailable'] ?? 0;
        if ($availKb <= 0) {
            $availKb = ($kb['MemFree'] ?? 0)
                + ($kb['Buffers'] ?? 0)
                + ($kb['Cached'] ?? 0)
                + ($kb['SReclaimable'] ?? 0)
                - ($kb['Shmem'] ?? 0);
        }
        if ($availKb < 0) {
            $availKb = $kb['MemFree'] ?? 0;
        }
        if ($totalKb > 0 && $availKb > $totalKb) {
            $availKb = $totalKb;
        }

        return $this->formatMemory($totalKb * 1024, $availKb * 1024);
    }

    /**
     * @return array<string, int>
     */
    private function parseProcMeminfoKb(string $meminfo): array
    {
        $kb = [];
        if (preg_match_all('/^(\w+):\s+(\d+)\s+kB/mi', $meminfo, $matches, PREG_SET_ORDER) === false) {
            return [];
        }
        foreach ($matches as $row) {
            $kb[$row[1]] = (int) $row[2];
        }

        return $kb;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function memoryFromPhpProcess(): array
    {
        $phpBytes = memory_get_usage(true);
        $limit    = $this->phpMemoryLimitBytes();
        $total    = $limit > 0 ? $limit : $phpBytes;
        $free     = $limit > 0 ? max(0, $limit - $phpBytes) : 0;

        return $this->formatMemory($total, $free);
    }

    private function phpMemoryLimitBytes(): int
    {
        $raw = trim((string) ini_get('memory_limit'));
        if ($raw === '' || $raw === '-1') {
            return 0;
        }
        $unit = strtolower(substr($raw, -1));
        $num  = (int) $raw;
        return match ($unit) {
            'g' => $num * 1024 * 1024 * 1024,
            'm' => $num * 1024 * 1024,
            'k' => $num * 1024,
            default => (int) $raw,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function cpuFromPhp(): array
    {
        $info = $this->emptyCpu();
        $info['architecture'] = php_uname('m');
        $info['model'] = php_uname('s') . ' ' . php_uname('r');
        $nproc = getenv('NUMBER_OF_PROCESSORS');
        if (is_numeric($nproc)) {
            $cores = (int) $nproc;
            $info['logical_cores'] = $cores;
            $info['physical_cores'] = $cores;
        }

        return $info;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function disksFromDf(): array
    {
        $disks = [];
        $output = @shell_exec('df -P 2>/dev/null');
        if (!is_string($output) || $output === '') {
            return [];
        }
        $lines = array_filter(explode("\n", trim($output)));
        array_shift($lines);
        foreach ($lines as $line) {
            $parts = preg_split('/\s+/', trim((string) $line));
            if (!is_array($parts) || count($parts) < 6) {
                continue;
            }
            $mount = $parts[5];
            if ($this->shouldSkipLinuxMount($mount, $parts[0])) {
                continue;
            }
            $total = @disk_total_space($mount);
            $free  = @disk_free_space($mount);
            if (!is_float($total) || $total <= 0) {
                continue;
            }
            $freeBytes = is_float($free) ? $free : 0.0;
            $used      = (float) $total - $freeBytes;
            $pct       = round($used / (float) $total * 100, 1);
            $disks[] = [
                'filesystem'     => $parts[0],
                'size'           => $this->formatBytes((float) $total),
                'used'           => $this->formatBytes($used),
                'available'      => $this->formatBytes($freeBytes),
                'use_percentage' => $pct . '%',
                'mounted_on'     => $mount,
            ];
        }

        return $disks;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function disksFromInstallPath(): array
    {
        $path = defined('BASE_PATH') ? (string) BASE_PATH : (string) getcwd();
        $total = @disk_total_space($path);
        $free  = @disk_free_space($path);
        if (!is_float($total) || $total <= 0) {
            $total = @disk_total_space('/');
            $free  = @disk_free_space('/');
            $path = '/';
        }
        if (!is_float($total) || $total <= 0) {
            return [];
        }
        $freeBytes = is_float($free) ? $free : 0.0;

        return [$this->formatDiskRow($path, $path, $total, $freeBytes)];
    }

    /**
     * @return array{
     *     total_bytes: int,
     *     free_bytes: int,
     *     disks: list<array<string, mixed>>,
     *     cpu: array<string, mixed>
     * }
     */
    private function windowsSnapshot(): array
    {
        if ($this->windowsSnapshot !== null) {
            return $this->windowsSnapshot;
        }

        $viaCom = $this->collectWindowsViaCom();
        if ($viaCom !== null && $viaCom['total_bytes'] > 0) {
            $this->windowsSnapshot = $viaCom;
            return $this->windowsSnapshot;
        }

        $viaCscript = $this->collectWindowsViaCscript();
        if ($viaCscript !== null && $viaCscript['total_bytes'] > 0) {
            $this->windowsSnapshot = $viaCscript;
            return $this->windowsSnapshot;
        }

        $this->windowsSnapshot = $this->collectWindowsViaPowershell();
        return $this->windowsSnapshot;
    }

    /**
     * COM 的 ExecQuery 不在 PHPStan stub 中，经 callable 调用。
     *
     * @return iterable<mixed>
     */
    private function wmiQuery(\COM $wmi, string $wql): iterable
    {
        $query = [$wmi, 'ExecQuery'];
        if (!is_callable($query)) {
            return [];
        }
        $rows = call_user_func($query, $wql);
        if (is_iterable($rows)) {
            return $rows;
        }

        return [];
    }

    /**
     * 进程内 COM/WMI，避免每次 fork PowerShell（通常 1–3 秒/次）。
     *
     * @return array{
     *     total_bytes: int,
     *     free_bytes: int,
     *     disks: list<array<string, mixed>>,
     *     cpu: array<string, mixed>
     * }|null
     */
    private function collectWindowsViaCom(): ?array
    {
        if (!class_exists('COM')) {
            return null;
        }

        try {
            $wmi = new \COM('WinMgmts:\\\\.\\root\\cimv2');

            $totalKb = 0;
            $freeKb  = 0;
            $osRows  = $this->wmiQuery($wmi, 'SELECT TotalVisibleMemorySize, FreePhysicalMemory FROM Win32_OperatingSystem');
            foreach ($osRows as $row) {
                $totalKb = $this->variantToInt($row->TotalVisibleMemorySize);
                $freeKb  = $this->variantToInt($row->FreePhysicalMemory);
                break;
            }

            $cpu = $this->emptyCpu();
            $cpuRows = $this->wmiQuery(
                $wmi,
                'SELECT Name, NumberOfCores, NumberOfLogicalProcessors, MaxClockSpeed, Architecture, LoadPercentage FROM Win32_Processor'
            );
            $loadSum = 0.0;
            $loadN   = 0;
            foreach ($cpuRows as $row) {
                $cpu['model'] = $this->variantToString($row->Name) ?: $cpu['model'];
                $cpu['physical_cores'] = $this->variantToInt($row->NumberOfCores);
                $cpu['logical_cores'] = $this->variantToInt($row->NumberOfLogicalProcessors);
                $maxMhz = $this->variantToInt($row->MaxClockSpeed);
                $cpu['max_frequency'] = $maxMhz > 0 ? round($maxMhz / 1000, 2) . ' GHz' : 'unknown';
                $cpu['architecture'] = $this->mapCpuArchitecture($this->variantToInt($row->Architecture));
                $loadSum += $this->variantToFloat($row->LoadPercentage);
                $loadN++;
            }
            // LoadPercentage 经 COM 常为 VT_NULL/0，改用 PerfRaw 两次采样
            $usage = $this->readWmiCpuUsage($wmi);
            if ($usage <= 0.0 && $loadN > 0) {
                $usage = $this->clampCpuUsage($loadSum / $loadN);
            }
            $cpu['current_usage'] = $usage;

            $disks = [];
            $diskRows = $this->wmiQuery($wmi, 'SELECT DeviceID, Size, FreeSpace FROM Win32_LogicalDisk WHERE DriveType=3');
            foreach ($diskRows as $row) {
                $device = $this->variantToString($row->DeviceID);
                $total  = $this->variantToFloat($row->Size);
                $free   = $this->variantToFloat($row->FreeSpace);
                if ($device === '' || $total <= 0) {
                    continue;
                }
                $disks[] = $this->formatDiskRow($device, $device . '\\', $total, $free);
            }

            if ($disks === []) {
                $disks = $this->phpLocalDisks();
            }

            return [
                'total_bytes' => $totalKb * 1024,
                'free_bytes'  => $freeKb * 1024,
                'disks'       => $disks,
                'cpu'         => $cpu,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * cscript + WMI 约 1s；PowerShell Get-CimInstance 常要 5s+。
     *
     * @return array{
     *     total_bytes: int,
     *     free_bytes: int,
     *     disks: list<array<string, mixed>>,
     *     cpu: array<string, mixed>
     * }|null
     */
    private function collectWindowsViaCscript(): ?array
    {
        $js = <<<'JS'
var wmi = GetObject("winmgmts:\\\\.\\root\\cimv2");
function first(q) {
  var e = new Enumerator(wmi.ExecQuery(q));
  e.moveFirst();
  return e.atEnd() ? null : e.item();
}
function esc(s) {
  return String(s).replace(/\\/g, "\\\\").replace(/"/g, '\\"');
}
function num(v) { return parseFloat(String(v)); }
function cpuUsage() {
  var q = "SELECT PercentProcessorTime, Timestamp_Sys100NS FROM Win32_PerfRawData_PerfOS_Processor WHERE Name='_Total'";
  var a = first(q);
  WScript.Sleep(200);
  var b = first(q);
  if (a && b) {
    var dd = num(b.Timestamp_Sys100NS) - num(a.Timestamp_Sys100NS);
    if (dd > 0) {
      var usage = (1 - (num(b.PercentProcessorTime) - num(a.PercentProcessorTime)) / dd) * 100;
      if (usage < 0) usage = 0;
      if (usage > 100) usage = 100;
      return Math.round(usage * 10) / 10;
    }
  }
  return 0;
}
var os = first("SELECT TotalVisibleMemorySize, FreePhysicalMemory FROM Win32_OperatingSystem");
var cpu = first("SELECT Name, NumberOfCores, NumberOfLogicalProcessors, MaxClockSpeed, Architecture, LoadPercentage FROM Win32_Processor");
if (!os || !cpu) { WScript.Quit(1); }
var load = cpuUsage();
if (!load && cpu.LoadPercentage) load = num(cpu.LoadPercentage);
var disks = [];
var e = new Enumerator(wmi.ExecQuery("SELECT DeviceID, Size, FreeSpace FROM Win32_LogicalDisk WHERE DriveType=3"));
for (; !e.atEnd(); e.moveNext()) {
  var d = e.item();
  disks.push('{"DeviceID":"'+esc(d.DeviceID)+'","Size":'+d.Size+',"FreeSpace":'+d.FreeSpace+'}');
}
WScript.StdOut.Write('{"os":{"TotalVisibleMemorySize":'+os.TotalVisibleMemorySize+',"FreePhysicalMemory":'+os.FreePhysicalMemory+'},"cpu":{"Name":"'+esc(cpu.Name)+'","NumberOfCores":'+cpu.NumberOfCores+',"NumberOfLogicalProcessors":'+cpu.NumberOfLogicalProcessors+',"MaxClockSpeed":'+cpu.MaxClockSpeed+',"Architecture":'+cpu.Architecture+',"LoadPercentage":'+load+'},"disks":['+disks.join(',')+']}');
JS;
        $file = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'novaphp_server_monitor.js';
        if (!is_file($file) || (string) file_get_contents($file) !== $js) {
            if (@file_put_contents($file, $js) === false) {
                return null;
            }
        }

        $output = shell_exec('cscript //Nologo //E:JScript ' . escapeshellarg($file));
        if (!is_string($output) || $output === '') {
            return null;
        }

        $start = strpos($output, '{');
        $end = strrpos($output, '}');
        if ($start === false || $end === false || $end < $start) {
            return null;
        }

        $decoded = json_decode(substr($output, $start, $end - $start + 1), true);
        if (!is_array($decoded)) {
            return null;
        }

        $metrics = $this->metricsFromWmiPayload($decoded);
        return $metrics['total_bytes'] > 0 ? $metrics : null;
    }

    /**
     * 单次 PowerShell：内存 + CPU + 本地盘。仅在 COM / cscript 都不可用时使用。
     *
     * @return array{
     *     total_bytes: int,
     *     free_bytes: int,
     *     disks: list<array<string, mixed>>,
     *     cpu: array<string, mixed>
     * }
     */
    private function collectWindowsViaPowershell(): array
    {
        $script = <<<'PS'
$ProgressPreference = 'SilentlyContinue'
$os = Get-CimInstance Win32_OperatingSystem | Select-Object TotalVisibleMemorySize, FreePhysicalMemory
$cpu = Get-CimInstance Win32_Processor | Select-Object Name, NumberOfCores, NumberOfLogicalProcessors, MaxClockSpeed, Architecture, LoadPercentage
$usage = 0
try {
  $a = Get-CimInstance Win32_PerfRawData_PerfOS_Processor -Filter "Name='_Total'"
  Start-Sleep -Milliseconds 200
  $b = Get-CimInstance Win32_PerfRawData_PerfOS_Processor -Filter "Name='_Total'"
  $dd = [double]$b.Timestamp_Sys100NS - [double]$a.Timestamp_Sys100NS
  if ($dd -gt 0) {
    $usage = [math]::Round([math]::Max(0, [math]::Min(100, (1 - (([double]$b.PercentProcessorTime - [double]$a.PercentProcessorTime) / $dd)) * 100)), 1)
  }
} catch {}
if ($usage -le 0 -and $cpu.LoadPercentage) { $usage = [double]$cpu.LoadPercentage }
foreach ($c in @($cpu)) { $c | Add-Member -NotePropertyName LoadPercentage -NotePropertyValue $usage -Force }
$disks = Get-CimInstance Win32_LogicalDisk -Filter 'DriveType=3' | Select-Object DeviceID, Size, FreeSpace
@{ os = $os; cpu = $cpu; disks = $disks } | ConvertTo-Json -Compress -Depth 5
PS;

        return $this->metricsFromWmiPayload($this->runPowershellJson($script));
    }

    /**
     * @param array<string, mixed>|null $data
     * @return array{
     *     total_bytes: int,
     *     free_bytes: int,
     *     disks: list<array<string, mixed>>,
     *     cpu: array<string, mixed>
     * }
     */
    private function metricsFromWmiPayload(?array $data): array
    {
        $cpu = $this->emptyCpu();
        $totalKb = 0;
        $freeKb  = 0;
        $disks   = [];

        if (is_array($data)) {
            $os = $data['os'] ?? [];
            if (is_array($os)) {
                $totalKb = (int) ($os['TotalVisibleMemorySize'] ?? 0);
                $freeKb  = (int) ($os['FreePhysicalMemory'] ?? 0);
            }

            $cpuRows = $this->normalizeNamedRows($data['cpu'] ?? null);
            $loadSum = 0.0;
            $loadN   = 0;
            foreach ($cpuRows as $row) {
                $cpu['model'] = (string) ($row['Name'] ?? $cpu['model']);
                $cpu['physical_cores'] = (int) ($row['NumberOfCores'] ?? 0);
                $cpu['logical_cores'] = (int) ($row['NumberOfLogicalProcessors'] ?? 0);
                $maxMhz = (int) ($row['MaxClockSpeed'] ?? 0);
                $cpu['max_frequency'] = $maxMhz > 0 ? round($maxMhz / 1000, 2) . ' GHz' : 'unknown';
                $cpu['architecture'] = $this->mapCpuArchitecture((int) ($row['Architecture'] ?? 9));
                $loadSum += (float) ($row['LoadPercentage'] ?? 0);
                $loadN++;
            }
            if ($loadN > 0) {
                $cpu['current_usage'] = round($loadSum / $loadN, 1);
            }

            foreach ($this->normalizeNamedRows($data['disks'] ?? null) as $row) {
                $device = (string) ($row['DeviceID'] ?? '');
                $total  = (float) ($row['Size'] ?? 0);
                $free   = (float) ($row['FreeSpace'] ?? 0);
                if ($device === '' || $total <= 0) {
                    continue;
                }
                $disks[] = $this->formatDiskRow($device, $device . '\\', $total, $free);
            }
        }

        if ($disks === []) {
            $disks = $this->phpLocalDisks();
        }

        return [
            'total_bytes' => $totalKb * 1024,
            'free_bytes'  => $freeKb * 1024,
            'disks'       => $disks,
            'cpu'         => $cpu,
        ];
    }

    /**
     * Windows 下 -Command + escapeshellarg 常被 cmd 吃掉换行，改用 -EncodedCommand。
     *
     * @return array<string, mixed>|null
     */
    private function runPowershellJson(string $script): ?array
    {
        $utf16 = function_exists('iconv')
            ? iconv('UTF-8', 'UTF-16LE', $script)
            : $this->asciiToUtf16Le($script);
        if (!is_string($utf16) || $utf16 === '') {
            return null;
        }

        $output = shell_exec('powershell -NoProfile -NonInteractive -NoLogo -OutputFormat Text -EncodedCommand ' . base64_encode($utf16));
        if (!is_string($output) || $output === '') {
            return null;
        }

        $start = strpos($output, '{');
        $end = strrpos($output, '}');
        if ($start === false || $end === false || $end < $start) {
            return null;
        }

        $decoded = json_decode(substr($output, $start, $end - $start + 1), true);
        return is_array($decoded) ? $decoded : null;
    }

    private function asciiToUtf16Le(string $script): string
    {
        $utf16 = '';
        $len = strlen($script);
        for ($i = 0; $i < $len; $i++) {
            $utf16 .= $script[$i] . "\0";
        }

        return $utf16;
    }

    /**
     * 不扫 A–Z：空软驱/断开的网络盘会让 is_dir 卡住数秒。
     *
     * @return list<array<string, mixed>>
     */
    private function phpLocalDisks(): array
    {
        $disks = [];
        // ponytail: skip A/B (empty floppy hang). Missing C–Z letters return false immediately.
        for ($i = 2; $i < 26; $i++) {
            $letter = chr(65 + $i);
            $path = $letter . ':\\';
            $total = @disk_total_space($path);
            $free  = @disk_free_space($path);
            if (!is_float($total) || $total <= 0) {
                continue;
            }
            $freeBytes = is_float($free) ? $free : 0.0;
            $disks[] = $this->formatDiskRow($letter . ':', $path, $total, $freeBytes);
        }

        return $disks;
    }

    /**
     * @return array<string, mixed>
     */
    private function getLinuxCpuInfo(): array
    {
        $info = $this->emptyCpu();
        if (!is_readable('/proc/cpuinfo')) {
            $info['architecture'] = php_uname('m');
            return $info;
        }

        $cpuinfo = (string) file_get_contents('/proc/cpuinfo');
        if (preg_match('/model name\s*:\s*(.+)/i', $cpuinfo, $matches) === 1) {
            $info['model'] = trim($matches[1]);
        }

        if (preg_match('/architecture\s*:\s*(.+)/i', $cpuinfo, $matches) === 1) {
            $info['architecture'] = trim($matches[1]);
        } elseif (preg_match('/Hardware\s*:\s*(.+)/i', $cpuinfo, $matches) === 1) {
            $info['architecture'] = trim($matches[1]);
        } else {
            $info['architecture'] = php_uname('m');
        }

        $physicalIds = [];
        $coreIds = [];
        $processors = 0;
        foreach (explode("\n", $cpuinfo) as $line) {
            if (preg_match('/^processor\s*:\s*(\d+)/i', $line, $m) === 1) {
                $processors = max($processors, (int) $m[1] + 1);
            }
            if (preg_match('/^physical id\s*:\s*(\d+)/i', $line, $m) === 1) {
                $physicalIds[(int) $m[1]] = true;
            }
            if (preg_match('/^core id\s*:\s*(\d+)/i', $line, $m) === 1) {
                $coreIds[(int) $m[1]] = true;
            }
        }

        $physicalCount = count($physicalIds);
        $info['physical_cores'] = $physicalCount > 0 ? $physicalCount * max(count($coreIds), 1) : $processors;
        $info['logical_cores'] = $processors;

        if (preg_match('/cpu MHz\s*:\s*([\d.]+)/i', $cpuinfo, $matches) === 1) {
            $info['max_frequency'] = round((float) $matches[1] / 1000, 2) . ' GHz';
        } elseif (preg_match('/cpu max MHz\s*:\s*([\d.]+)/i', $cpuinfo, $matches) === 1) {
            $info['max_frequency'] = round((float) $matches[1] / 1000, 2) . ' GHz';
        }

        $info['current_usage'] = $this->getLinuxCpuUsage();

        return $info;
    }

    private function getLinuxCpuUsage(): float
    {
        if (!is_readable('/proc/stat')) {
            return 0.0;
        }

        $stat1 = $this->readCpuStats();
        if (!$this->isSwooleRuntime()) {
            usleep(50000);
        }
        $stat2 = $this->readCpuStats();

        $totalDiff = $stat2['total'] - $stat1['total'];
        $idleDiff  = $stat2['idle'] - $stat1['idle'];
        if ($totalDiff > 0) {
            return round(($totalDiff - $idleDiff) / $totalDiff * 100, 1);
        }

        return 0.0;
    }

    /**
     * @return array{total: int, idle: int}
     */
    private function readCpuStats(): array
    {
        $stat = (string) file_get_contents('/proc/stat');
        if (preg_match('/cpu\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s+(\d+)/', $stat, $matches) === 1) {
            $user    = (int) $matches[1];
            $nice    = (int) $matches[2];
            $system  = (int) $matches[3];
            $idle    = (int) $matches[4];
            $iowait  = (int) $matches[5];
            $irq     = (int) $matches[6];
            $softirq = (int) $matches[7];

            return [
                'total' => $user + $nice + $system + $idle + $iowait + $irq + $softirq,
                'idle'  => $idle,
            ];
        }

        return ['total' => 0, 'idle' => 0];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyCpu(): array
    {
        return [
            'architecture'   => 'unknown',
            'model'          => 'unknown',
            'physical_cores' => 0,
            'logical_cores'  => 0,
            'max_frequency'  => 'unknown',
            'current_usage'  => 0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatMemory(int $totalBytes, int $freeBytes): array
    {
        $usedBytes = max(0, $totalBytes - $freeBytes);
        $phpBytes  = memory_get_usage(true);
        $rate      = $totalBytes > 0 ? round($usedBytes / $totalBytes * 100, 1) : 0;

        return [
            'total' => $this->formatBytes($totalBytes),
            'used'  => $this->formatBytes($usedBytes),
            'free'  => $this->formatBytes($freeBytes),
            'php'   => $this->formatBytes($phpBytes),
            'rate'  => (string) $rate,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatDiskRow(string $filesystem, string $mountedOn, float $total, float $free): array
    {
        $used = max(0.0, $total - $free);
        $pct  = $total > 0 ? round($used / $total * 100, 1) : 0;

        return [
            'filesystem'     => $filesystem,
            'size'           => $this->formatBytes($total),
            'used'           => $this->formatBytes($used),
            'available'      => $this->formatBytes($free),
            'use_percentage' => $pct . '%',
            'mounted_on'     => $mountedOn,
        ];
    }

    /**
     * ConvertTo-Json 单对象是 assoc，多对象是 list。
     *
     * @param mixed $raw
     * @return list<array<string, mixed>>
     */
    private function normalizeNamedRows(mixed $raw): array
    {
        if (!is_array($raw) || $raw === []) {
            return [];
        }
        if (array_is_list($raw)) {
            $rows = [];
            foreach ($raw as $item) {
                if (is_array($item)) {
                    $rows[] = $item;
                }
            }
            return $rows;
        }

        return [$raw];
    }

    private function mapCpuArchitecture(int $code): string
    {
        return match ($code) {
            0 => 'x86',
            1 => 'MIPS',
            2 => 'Alpha',
            5 => 'ARM',
            6 => 'IA64',
            9 => 'x64',
            12 => 'ARM64',
            default => 'unknown',
        };
    }

    private function shouldSkipLinuxMount(string $mount, string $fs): bool
    {
        if (str_starts_with($mount, '/snap') || str_starts_with($mount, '/run') || str_starts_with($mount, '/sys') || str_starts_with($mount, '/proc') || str_starts_with($mount, '/dev')) {
            return $mount !== '/dev';
        }

        return str_contains($fs, 'tmpfs') || str_contains($fs, 'overlay') || $fs === 'efivarfs';
    }

    /**
     * PERF_100NSEC_TIMER_INV：PercentProcessorTime 是空闲 100ns 滴答。
     *
     * @param float $idle1 第一次空闲滴答
     * @param float $ts1   第一次时间戳
     * @param float $idle2 第二次空闲滴答
     * @param float $ts2   第二次时间戳
     * @return float 0–100 的使用率
     */
    private function cpuUsageFromPerfRaw(float $idle1, float $ts1, float $idle2, float $ts2): float
    {
        $idleDelta = $idle2 - $idle1;
        $timeDelta = $ts2 - $ts1;
        if ($timeDelta <= 0.0) {
            return 0.0;
        }

        return $this->clampCpuUsage((1.0 - $idleDelta / $timeDelta) * 100.0);
    }

    /**
     * @param float $usage 原始使用率
     * @return float 限制在 0–100 后保留 1 位小数
     */
    private function clampCpuUsage(float $usage): float
    {
        if (!is_finite($usage)) {
            return 0.0;
        }

        return round(max(0.0, min(100.0, $usage)), 1);
    }

    /**
     * Win32_Processor.LoadPercentage 在 COM 下经常是空 VARIANT。
     * 对 Win32_PerfRawData_PerfOS_Processor(_Total) 采两次样。
     *
     * @param \COM $wmi WMI 连接
     * @return float
     */
    private function readWmiCpuUsage(\COM $wmi): float
    {
        $a = $this->readWmiPerfRaw($wmi);
        if ($a === null) {
            return $this->readWmiFormattedCpuUsage($wmi);
        }
        if (!$this->isSwooleRuntime()) {
            usleep(200000);
        }
        $b = $this->readWmiPerfRaw($wmi);
        if ($b === null) {
            return 0.0;
        }

        return $this->cpuUsageFromPerfRaw($a['idle'], $a['ts'], $b['idle'], $b['ts']);
    }

    /**
     * @param \COM $wmi WMI 连接
     * @return array{idle: float, ts: float}|null
     */
    private function readWmiPerfRaw(\COM $wmi): ?array
    {
        $rows = $this->wmiQuery(
            $wmi,
            "SELECT PercentProcessorTime, Timestamp_Sys100NS FROM Win32_PerfRawData_PerfOS_Processor WHERE Name='_Total'"
        );
        foreach ($rows as $row) {
            if (!is_object($row)) {
                continue;
            }
            $idle = $this->variantToFloat($this->comProperty($row, 'PercentProcessorTime'));
            $ts   = $this->variantToFloat($this->comProperty($row, 'Timestamp_Sys100NS', 'TimeStamp_Sys100NS'));
            if ($ts > 0.0) {
                return ['idle' => $idle, 'ts' => $ts];
            }
        }

        return null;
    }

    /**
     * @param \COM $wmi WMI 连接
     * @return float
     */
    private function readWmiFormattedCpuUsage(\COM $wmi): float
    {
        $read = function () use ($wmi): float {
            $rows = $this->wmiQuery(
                $wmi,
                "SELECT PercentProcessorTime FROM Win32_PerfFormattedData_PerfOS_Processor WHERE Name='_Total'"
            );
            foreach ($rows as $row) {
                if (is_object($row)) {
                    return $this->variantToFloat($this->comProperty($row, 'PercentProcessorTime'));
                }
            }

            return 0.0;
        };

        $first = $read();
        if ($first > 0.0) {
            return $this->clampCpuUsage($first);
        }
        if (!$this->isSwooleRuntime()) {
            usleep(200000);
        }

        return $this->clampCpuUsage($read());
    }

    /**
     * @param object $row  WMI 行对象
     * @param string ...$names 属性名，按顺序尝试
     * @return mixed
     */
    private function comProperty(object $row, string ...$names): mixed
    {
        foreach ($names as $name) {
            if (!isset($row->{$name})) {
                continue;
            }

            return $row->{$name};
        }

        return null;
    }

    private function variantToInt(mixed $value): int
    {
        return (int) $this->variantToFloat($value);
    }

    private function variantToFloat(mixed $value): float
    {
        if ($value === null || $value === false) {
            return 0.0;
        }
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (float) $value;
        }
        if (is_object($value) && method_exists($value, '__toString')) {
            $text = (string) $value;
            if (is_numeric($text)) {
                return (float) $text;
            }
        }

        return 0.0;
    }

    private function variantToString(mixed $value): string
    {
        if (is_string($value)) {
            return trim($value);
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_object($value) && method_exists($value, '__toString')) {
            return trim((string) $value);
        }

        return '';
    }

    private function formatBytes(int|float $bytes): string
    {
        if ($bytes <= 0) {
            return '0 B';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = (int) floor(log($bytes, 1024));
        $i = min($i, count($units) - 1);

        return round($bytes / (1024 ** $i), 2) . ' ' . $units[$i];
    }

    private function errorReportingToString(int $level): string
    {
        if ($level === 0) {
            return 'Off (0)';
        }
        $map = [
            E_ALL        => 'E_ALL',
            E_ERROR      => 'E_ERROR',
            E_WARNING    => 'E_WARNING',
            E_NOTICE     => 'E_NOTICE',
            E_DEPRECATED => 'E_DEPRECATED',
        ];
        foreach ($map as $const => $name) {
            if ($level === $const) {
                return "{$name} ({$level})";
            }
        }

        return (string) $level;
    }
}
