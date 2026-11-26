<?php

namespace UprzejmieDonosze\Tests\Store;

use cache\Type;
use user\User;
use UprzejmieDonosze\Tests\DatabaseTestCase;

class SubscriptionTest extends DatabaseTestCase
{
    private const EMAIL = 'subscription-test@nieradka.net';
    private mixed $patronsBefore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->patronsBefore = \cache\get(Type::Patronite, '');
        $this->setPatron(null);
    }

    protected function tearDown(): void
    {
        \cache\delete(Type::Patronite, '');
        if ($this->patronsBefore) \cache\set(Type::Patronite, '', $this->patronsBefore, 0, 60);
        parent::tearDown();
    }

    private function user(): User
    {
        $user = new User();
        $user->data->email = self::EMAIL;
        return $user;
    }

    /** @param array{amount:int,active:bool}|null $patron */
    private function setPatron(?array $patron): void
    {
        $patrons = ['someone-else@example.com' => ['amount' => 5, 'note' => '', 'active' => true]];
        if ($patron) $patrons[self::EMAIL] = $patron + ['note' => ''];
        \cache\set(Type::Patronite, '', $patrons, 0, 60);
    }

    private function subscriber(int $threshold, string $expires = '+30 days', array $extra = []): array
    {
        return ['subscriptions' => ["net.uprzejmiedonosze.pro.sub$threshold" =>
            $extra + ['expires_date' => gmdate('c', strtotime($expires)), 'refunded_at' => null, 'is_sandbox' => false]]];
    }

    private function sync(array $subscriber): void
    {
        \subscription\sync(self::EMAIL, fn() => $subscriber);
    }

    public function testAppUserIdIsStableAndHidesTheEmail(): void
    {
        $id = \subscription\appUserId(self::EMAIL);
        $this->assertSame($id, \subscription\appUserId(self::EMAIL));
        $this->assertStringNotContainsString('@', $id);
        $this->assertSame([self::EMAIL], \subscription\emailsFor([$id, 'ud-unknown', $id]));
    }

    public function testSubscriptionGivesPatronLimitAndPerks(): void
    {
        $this->assertFalse($this->user()->isPatron());
        $this->sync($this->subscriber(25));
        $this->assertSame(['limit' => 300, 'tier' => 'patron-25'], \quota\tierFor($this->user()));
        $this->assertTrue($this->user()->isPatron());
        $this->assertTrue(\assistant\attachments\isAllowed($this->user()));
    }

    public function testHigherOfPatroniteAndSubscriptionWins(): void
    {
        $this->sync($this->subscriber(10));
        $this->setPatron(['amount' => 50, 'active' => true]);
        $this->assertNull(\quota\tierFor($this->user())['limit']);
        $this->setPatron(['amount' => 5, 'active' => true]);
        $this->assertSame(100, \quota\tierFor($this->user())['limit']);
    }

    public function testSubscriberIsNotAFormerPatron(): void
    {
        $this->setPatron(['amount' => 25, 'active' => false]);
        $this->assertTrue($this->user()->isFormerPatron());
        $this->sync($this->subscriber(10));
        $this->assertFalse($this->user()->isFormerPatron());
    }

    public function testExpiredRefundedAndUnknownProductsDoNotCount(): void
    {
        $now = time();
        $this->assertSame(0, \subscription\fromSubscriber($this->subscriber(50, '-1 day'), $now)['amount']);
        $this->assertSame(0, \subscription\fromSubscriber($this->subscriber(50, '+1 day', ['refunded_at' => '2026-01-01T00:00:00Z']), $now)['amount']);
        $this->assertSame(0, \subscription\fromSubscriber(['subscriptions' => ['other' => ['expires_date' => gmdate('c', $now + 100)]]], $now)['amount']);
        $this->assertSame(0, \subscription\fromSubscriber([], $now)['amount']);
    }

    public function testGracePeriodKeepsTheSubscription(): void
    {
        $sub = $this->subscriber(10, '-1 day', ['grace_period_expires_date' => gmdate('c', time() + 86400)]);
        $this->assertSame(10, \subscription\fromSubscriber($sub, time())['amount']);
    }

    public function testStatusAndRemove(): void
    {
        $this->sync($this->subscriber(50));
        $status = \subscription\status(self::EMAIL);
        $this->assertSame('net.uprzejmiedonosze.pro.sub50', $status['productId']);
        \subscription\remove(self::EMAIL);
        $this->assertSame(0, \subscription\amount(self::EMAIL));
    }

    public function testRecentlyCheckedExpiredRowDoesNotCallRevenueCat(): void
    {
        $this->sync($this->subscriber(10));
        \store\prepare('UPDATE subscriptions SET expires_at = :x, checked_at = :t')
            ->execute([':x' => time() - 10, ':t' => time()]);
        $this->assertSame(0, \subscription\amount(self::EMAIL));
        $this->assertNull(\subscription\status(self::EMAIL)['productId']);
    }

    public function testQuotaMessageForIosHasNoOutsidePaymentLink(): void
    {
        $status = ['limit' => 50, 'windowDays' => 30, 'resetsAt' => null];
        try {
            $_SERVER['HTTP_X_UD_CLIENT'] = 'pro/1.5.0 (12; ios)';
            $this->assertStringNotContainsString('patronite', (new \quota\QuotaExceededException($status))->getMessage());
            $_SERVER['HTTP_X_UD_CLIENT'] = 'pro/1.5.0 (12; android)';
            $this->assertStringContainsString('patronite', (new \quota\QuotaExceededException($status))->getMessage());
        } finally {
            unset($_SERVER['HTTP_X_UD_CLIENT']);
        }
    }
}
