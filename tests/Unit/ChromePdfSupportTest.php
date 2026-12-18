<?php

namespace Tests\Unit;

use App\Support\ChromePdfSupport;
use PHPUnit\Framework\TestCase;

class ChromePdfSupportTest extends TestCase
{
    public function test_auto_detection_requires_driver_and_explicit_paths_require_an_executable_file(): void
    {
        $this->assertFalse((new ChromePdfSupport(false, null))->available);
        $this->assertFalse((new ChromePdfSupport(false, PHP_BINARY))->available);
        $this->assertTrue((new ChromePdfSupport(true, null))->available);
        $this->assertFalse((new ChromePdfSupport(true, __DIR__))->available);
        $this->assertFalse((new ChromePdfSupport(true, __DIR__.'/missing'))->available);
        $this->assertTrue((new ChromePdfSupport(true, PHP_BINARY))->available);
    }
}
