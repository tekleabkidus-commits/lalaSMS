<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\Messaging\MessageState;
use App\Domain\Tenancy\TenantScope;
use DomainException;
use PHPUnit\Framework\TestCase;

final class FoundationTest extends TestCase
{
    public function test_unknown_cannot_be_blindly_requeued(): void
    {
        self::assertFalse(MessageState::Unknown->allows(MessageState::Queued));
        self::assertTrue(MessageState::Unknown->allows(MessageState::Delivered));
    }

    public function test_delivery_is_terminal(): void
    {
        foreach (MessageState::cases() as $state) {
            self::assertFalse(MessageState::Delivered->allows($state));
        }
    }

    public function test_tenant_cannot_access_another_tenant(): void
    {
        $scope = new TenantScope('tenant-a');
        $scope->assertOwns('tenant-a');
        $this->expectException(DomainException::class);
        $scope->assertOwns('tenant-b');
    }
}
