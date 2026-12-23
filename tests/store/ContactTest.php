<?PHP

use cache\Type;
use UprzejmieDonosze\Tests\DatabaseTestCase;

class ContactTest extends DatabaseTestCase
{
    private mixed $patronsBefore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->patronsBefore = \cache\get(Type::Patronite, '');
    }

    protected function tearDown(): void
    {
        \cache\delete(Type::Patronite, '');
        if ($this->patronsBefore) \cache\set(Type::Patronite, '', $this->patronsBefore, 0, 60);
        parent::tearDown();
    }

    private function patrons(array $records): void
    {
        \cache\set(Type::Patronite, '', \patronite\index($records), 0, 60);
    }

    private function user(string $email, int $appsCount): void
    {
        \store\set('users', $email, json_encode(['added' => '2023-05-01T10:00:00', 'appsCount' => $appsCount]));
    }

    private function active(string $email, int $amount, int $total, int $id = 1, ?string $note = null): array
    {
        return ['id' => $id, 'email' => $email, 'amount' => $amount, 'status' => 'aktywna', 'totalAmount' => $total, 'note' => $note];
    }

    private function cancelled(string $email, int $amount, int $charges, int $id = 1): array
    {
        return ['id' => $id, 'email' => $email, 'amount' => $amount, 'totalCharges' => $charges];
    }

    public function testActivePatronWithAccount(): void
    {
        $this->patrons([$this->active('kontakt-test@example.com', 25, 750)]);
        $this->user('Kontakt-Test@example.com', 273);

        $this->assertSame(
            ['KONTAKT-test@example.com' => 'Patron 25 zł, łącznie 750 zł. W UD od 2023, 273 zgłoszenia'],
            \contact\describe(['KONTAKT-test@example.com'])
        );
    }

    public function testFormerPatronSumsEveryTierAndIsAnEstimate(): void
    {
        $this->patrons([$this->cancelled('byly@example.com', 50, 4), $this->cancelled('byly@example.com', 10, 5)]);

        $this->assertSame(
            ['byly@example.com' => 'Były patron 50 zł, łącznie ok. 250 zł'],
            \contact\describe(['byly@example.com'])
        );
    }

    public function testSameSubscriptionOnBothListsIsCountedOnce(): void
    {
        $record = $this->active('konczy@example.com', 25, 150, id: 7);
        $record['status'] = 'nieaktywna';
        $this->patrons([$record, $this->cancelled('konczy@example.com', 25, 6, id: 7)]);

        $this->assertSame('Były patron 25 zł, łącznie 150 zł', \contact\describe(['konczy@example.com'])['konczy@example.com']);
    }

    public function testAccountUnderAddressFromPatronNote(): void
    {
        $this->patrons([$this->active('platnosci@example.com', 10, 30, note: 'konto-ud@example.com')]);
        $this->user('konto-ud@example.com', 1);

        $expected = 'Patron 10 zł, łącznie 30 zł. W UD od 2023, 1 zgłoszenie';
        $this->assertSame(
            ['platnosci@example.com' => $expected, 'konto-ud@example.com' => $expected],
            \contact\describe(['platnosci@example.com', 'konto-ud@example.com'])
        );
    }

    public function testUnknownAddressIsOmitted(): void
    {
        $this->patrons([$this->active('ktos@example.com', 10, 10)]);

        $this->assertSame([], \contact\describe(['nikt@example.com']));
        $this->assertSame([], \contact\describe([]));
    }

    public function testReportsNoun(): void
    {
        foreach ([0 => 'zgłoszeń', 1 => 'zgłoszenie', 4 => 'zgłoszenia', 5 => 'zgłoszeń', 12 => 'zgłoszeń', 22 => 'zgłoszenia'] as $n => $noun) {
            $this->assertSame($noun, \contact\reportsNoun($n), "$n");
        }
    }
}
