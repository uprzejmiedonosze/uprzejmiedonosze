<?PHP

use cache\Type;
use PHPUnit\Framework\TestCase;

class PatroniteTest extends TestCase
{
    private mixed $patronsBefore;

    protected function setUp(): void
    {
        $this->patronsBefore = \cache\get(Type::Patronite, '');
        \cache\delete(Type::Patronite, '');
    }

    protected function tearDown(): void
    {
        \cache\delete(Type::Patronite, '');
        if ($this->patronsBefore) \cache\set(Type::Patronite, '', $this->patronsBefore, 0, 60);
    }

    private function record(string $email, int $amount, ?string $status = 'aktywna', ?string $note = null): array
    {
        return ['email' => $email, 'amount' => $amount, 'status' => $status, 'note' => $note];
    }

    public function testActiveRecordWinsRegardlessOfOrder(): void
    {
        // po zmianie progu: stara subskrypcja jako anulowana, nowa aktywna, ten sam adres
        $old = $this->record('a@example.com', 50, null);
        $new = $this->record('a@example.com', 25);

        foreach ([[$old, $new], [$new, $old]] as $records) {
            $patron = \patronite\index($records)['a@example.com'];
            $this->assertTrue($patron['active']);
            $this->assertSame(25, $patron['amount']);
        }
    }

    public function testHigherAmountWinsAmongActive(): void
    {
        $patrons = \patronite\index([$this->record('a@example.com', 25), $this->record('a@example.com', 10)]);
        $this->assertSame(25, $patrons['a@example.com']['amount']);
    }

    public function testOwnRecordIsNotMarkedAsDuplicateByItsNote(): void
    {
        $patrons = \patronite\index([$this->record('a@example.com', 10, 'aktywna', 'A@example.com')]);
        $this->assertArrayNotHasKey('duplicate', $patrons['a@example.com']);
    }

    public function testEmailsAreNormalizedAlsoInNotes(): void
    {
        $patrons = \patronite\index([
            $this->record(' Jan.Kowalski@Example.com ', 10, 'aktywna', 'konto: Drugi@Example.com; trzeci@example.com.'),
        ]);

        $this->assertSame(
            ['jan.kowalski@example.com', 'drugi@example.com', 'trzeci@example.com'],
            array_keys($patrons)
        );
        \patronite\store($patrons);
        $this->assertTrue(\patronite\is('JAN.kowalski@example.com '));
        $this->assertFalse(\patronite\isFormer('jan.kowalski@example.com'));
    }

    public function testStoreClearsStatsOnlyForChangedAccounts(): void
    {
        \patronite\store(\patronite\index([
            $this->record('upgrade@example.com', 10),
            $this->record('same@example.com', 10),
            $this->record('gone@example.com', 10),
        ]));
        $emails = ['Upgrade@example.com', 'same@example.com', 'gone@example.com', 'new@example.com'];
        foreach ($emails as $email) \cache\set(Type::UserStats, $email, ['cached'], 0, 60);

        \patronite\store(\patronite\index([
            $this->record('upgrade@example.com', 25),
            $this->record('same@example.com', 10),
            $this->record('new@example.com', 10),
        ]));

        $cached = array_values(array_filter($emails, fn($email) => (bool)\cache\get(Type::UserStats, $email)));
        $this->assertSame(['same@example.com'], $cached);
        \cache\delete(Type::UserStats, 'same@example.com');
    }
}
