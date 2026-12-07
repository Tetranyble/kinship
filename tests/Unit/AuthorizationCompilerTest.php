<?php

namespace Tetranyble\Kinship\Tests\Unit;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tetranyble\Kinship\Cache\AuthorizationCompiler;

final class AuthorizationCompilerTest extends TestCase
{
    public function test_repeated_timestamps_preserve_scope_and_transition_boundaries(): void
    {
        $compiler = new AuthorizationCompiler;
        $start = '2026-12-06 12:00:00';
        $end = '2026-12-20 12:00:00';
        $now = strtotime($start.' UTC');
        $rows = [
            $this->grant(null, 1),
            $this->grant(null, 2),
            $this->grant('dashboard.view', null),
            $this->grant('payment.approve', 1, $start, $end),
            $this->grant('payment.approve', 1, $start, $end),
            $this->grant('payment.view', 1, $start, $end),
            $this->grant('payment.approve', 2),
            $this->grant('audit.view', 2, $end),
            $this->grant('foreign.view', 3, $start, $end),
        ];

        $before = $compiler->compile($rows, $now - 1);
        $this->assertFalse($before->has('payment.approve', 1));
        $this->assertSame($now, $before->validUntil);

        $active = $compiler->compile($rows, $now);
        $this->assertSame(strtotime($end.' UTC'), $active->validUntil);
        $this->assertTrue($active->has('payment.approve', 1));
        $this->assertTrue($active->has('payment.approve', 2));
        $this->assertFalse($active->has('payment.approve'));
        $this->assertFalse($active->has('payment.view', 2));
        $this->assertFalse($active->has('foreign.view', 3));
        $this->assertFalse($active->has('dashboard.view', 3));
        $this->assertFalse($active->has('audit.view', 2));

        $expired = $compiler->compile($rows, strtotime($end.' UTC'));
        $this->assertFalse($expired->has('payment.approve', 1));
        $this->assertTrue($expired->has('payment.approve', 2));
        $this->assertTrue($expired->has('audit.view', 2));
        $this->assertNull($expired->validUntil);
    }

    public function test_invalid_dates_are_still_rejected_after_valid_dates(): void
    {
        $compiler = new AuthorizationCompiler;
        $this->expectException(RuntimeException::class);
        $compiler->compile([
            $this->grant('view', null, '2026-12-06 12:00:00'),
            $this->grant('approve', null, '2026-02-30 12:00:00'),
        ], 0);
    }

    public function test_mutable_dates_are_evaluated_for_each_row(): void
    {
        $date = new DateTime('2026-12-06 12:00:00', new DateTimeZone('UTC'));
        $now = $date->getTimestamp();
        $rows = (function () use ($date) {
            yield $this->grant('first', null, $date);
            $date->modify('+1 day');
            yield $this->grant('second', null, $date);
        })();
        $snapshot = (new AuthorizationCompiler)->compile($rows, $now);
        $this->assertTrue($snapshot->has('first'));
        $this->assertFalse($snapshot->has('second'));
        $this->assertSame($now + 86400, $snapshot->validUntil);
    }

    public function test_utc_strings_and_datetime_objects_retain_original_semantics(): void
    {
        $date = new DateTimeImmutable('2026-12-06 13:00:00+01:00');
        $now = $date->getTimestamp();
        $compiler = new AuthorizationCompiler;
        $snapshot = $compiler->compile([
            $this->grant('string', null, '2026-12-06 12:00:00'),
            $this->grant('object', null, $date),
            $this->grant('invalid.window', null, $date, $date),
            $this->grant('expired', null, null, $date),
        ], $now);
        $this->assertSame(['string', 'object'], $snapshot->names());
        $this->assertNull($snapshot->validUntil);
    }

    private function grant(?string $name, ?int $unit, mixed $start = null, mixed $end = null): object
    {
        return (object) ['name' => $name, 'unit_id' => $unit, 'starts_at' => $start, 'expires_at' => $end];
    }
}
