<?php
declare(strict_types=1);
use App\Domain\Messaging\MessageState;
use App\Domain\Tenancy\TenantScope;
use PHPUnit\Framework\TestCase;

final class FoundationTest extends TestCase
{
    public function testUnknownCannotBeBlindlyRequeued(): void
    {
        self::assertFalse(MessageState::Unknown->allows(MessageState::Queued));
        self::assertTrue(MessageState::Unknown->allows(MessageState::Delivered));
    }

    public function testDeliveryIsTerminal(): void
    {
        foreach (MessageState::cases() as $state) {
            self::assertFalse(MessageState::Delivered->allows($state));
        }
    }

    public function testTenantCannotAccessAnotherTenant(): void
    {
        $scope = new TenantScope('tenant-a');
        $scope->assertOwns('tenant-a');
        $this->expectException(\DomainException::class);
        $scope->assertOwns('tenant-b');
    }
}
