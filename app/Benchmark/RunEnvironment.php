<?php

namespace App\Benchmark;

use Closure;

/**
 * Where a benchmark ran: the blog commit and the machine. The command and file readers are
 * passed in, so every branch (dirty tree, macOS, Linux) is testable on any machine.
 */
final class RunEnvironment
{
    /**
     * @param  Closure(string): string  $git  runs "git <args>" in the repository, '' on failure
     */
    public static function commit(Closure $git, ?string $declared = null): string
    {
        // git cannot read the repository (a worktree mounted in a container): the commit the runner declares
        $fallback = $declared !== null && $declared !== '' ? $declared.' (declared by BENCH_BLOG_COMMIT)' : 'unknown';
        $commit = $git('rev-parse HEAD');
        if ($commit === '') {
            return $fallback;
        }
        if ($git('status --porcelain --untracked-files=no') !== '') {
            $commit .= ' (with uncommitted changes)';
        }

        return $commit;
    }

    /**
     * @param  Closure(string): string  $read  runs a shell command, '' on failure
     * @param  Closure(string): string  $file  reads a file, '' on failure
     * @return array{os: string, cpu: string, cores: int, memory_gb: float}
     */
    public static function hardware(string $osFamily, Closure $read, Closure $file): array
    {
        if ($osFamily === 'Darwin') {
            $cpu = $read('sysctl -n machdep.cpu.brand_string');
            $cores = (int) $read('sysctl -n hw.ncpu');
            $memory = (int) $read('sysctl -n hw.memsize');
            $os = 'macOS '.$read('sw_vers -productVersion').' '.php_uname('m');
        } else {
            preg_match('/^model name\s*:\s*(.+)$/m', $file('/proc/cpuinfo'), $match);
            $cpu = $match[1] ?? php_uname('m');
            $cores = (int) $read('nproc');
            preg_match('/^MemTotal:\s+(\d+) kB/m', $file('/proc/meminfo'), $mem);
            $memory = (int) ($mem[1] ?? 0) * 1024;
            $os = php_uname('s').' '.php_uname('r').' '.php_uname('m');
        }

        return ['os' => $os, 'cpu' => $cpu ?: 'unknown', 'cores' => $cores, 'memory_gb' => round($memory / 1024 ** 3, 1)];
    }

    /**
     * The machine behind a container: PHP inside Docker sees the VM only, so the host is declared by the
     * caller (BENCH_HOST_DESCRIPTION, for example "Apple M4 Pro, 14 cores, 24 GB, macOS 15.4.1").
     */
    public static function host(?string $declared): string
    {
        return $declared !== null && trim($declared) !== '' ? trim($declared) : 'not declared (the hardware line is what PHP sees)';
    }
}
