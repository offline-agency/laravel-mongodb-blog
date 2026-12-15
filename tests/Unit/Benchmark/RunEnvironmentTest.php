<?php

namespace Tests\Unit\Benchmark;

use App\Benchmark\RunEnvironment;
use PHPUnit\Framework\TestCase;

class RunEnvironmentTest extends TestCase
{
    public function test_the_commit_says_when_the_tree_has_uncommitted_changes(): void
    {
        $clean = fn (string $args) => $args === 'rev-parse HEAD' ? 'abc123' : '';
        $dirty = fn (string $args) => $args === 'rev-parse HEAD' ? 'abc123' : ' M app/Models/Article.php';

        $this->assertSame('abc123', RunEnvironment::commit($clean));
        $this->assertSame('abc123 (with uncommitted changes)', RunEnvironment::commit($dirty));
        $this->assertSame('unknown', RunEnvironment::commit(fn () => ''));
        $this->assertSame('unknown', RunEnvironment::commit(fn () => '', ''));
        $this->assertSame('c912919 (declared by BENCH_BLOG_COMMIT)', RunEnvironment::commit(fn () => '', 'c912919'));
        $this->assertSame('abc123', RunEnvironment::commit($clean, 'c912919'));
    }

    public function test_macos_hardware_is_read_from_sysctl(): void
    {
        $read = fn (string $command) => [
            'sysctl -n machdep.cpu.brand_string' => 'Apple M3',
            'sysctl -n hw.ncpu' => '8',
            'sysctl -n hw.memsize' => (string) (16 * 1024 ** 3),
            'sw_vers -productVersion' => '15.1',
        ][$command];

        $hardware = RunEnvironment::hardware('Darwin', $read, fn () => '');

        $this->assertSame('Apple M3', $hardware['cpu']);
        $this->assertSame(8, $hardware['cores']);
        $this->assertSame(16.0, $hardware['memory_gb']);
        $this->assertStringStartsWith('macOS 15.1 ', $hardware['os']);
    }

    public function test_linux_hardware_is_read_from_proc(): void
    {
        $file = fn (string $path) => [
            '/proc/cpuinfo' => "processor\t: 0\nmodel name\t: AMD EPYC 7763\n",
            '/proc/meminfo' => "MemTotal:       16777216 kB\n",
        ][$path];

        $hardware = RunEnvironment::hardware('Linux', fn () => '4', $file);

        $this->assertSame('AMD EPYC 7763', $hardware['cpu']);
        $this->assertSame(4, $hardware['cores']);
        $this->assertSame(16.0, $hardware['memory_gb']);
    }

    public function test_unknown_hardware_does_not_fail(): void
    {
        $hardware = RunEnvironment::hardware('Linux', fn () => '', fn () => '');

        $this->assertSame(php_uname('m') ?: 'unknown', $hardware['cpu']);
        $this->assertSame(0, $hardware['cores']);
        $this->assertSame(0.0, $hardware['memory_gb']);
    }

    public function test_the_host_behind_docker_is_what_the_caller_declares(): void
    {
        $this->assertSame('Apple M4 Pro, 14 cores, 24 GB, macOS 15.4.1', RunEnvironment::host('  Apple M4 Pro, 14 cores, 24 GB, macOS 15.4.1 '));
        $this->assertSame('not declared (the hardware line is what PHP sees)', RunEnvironment::host(null));
        $this->assertSame('not declared (the hardware line is what PHP sees)', RunEnvironment::host('   '));
    }
}
