<?php

namespace UprzejmieDonosze\Tests\Assistant;

require_once __DIR__ . '/../../export/inc/handlers/AbstractHandler.php';
require_once __DIR__ . '/../../export/inc/handlers/ChatHandler.php';

use assistant\ChatClient;
use OpenAI\Responses\Responses\CreateResponse;
use OpenAI\Testing\ClientFake;
use OpenAI\Testing\Enums\OverrideStrategy;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use UprzejmieDonosze\Tests\DatabaseTestCase;
use user\User;

class ChatHandlerTest extends DatabaseTestCase
{
    private const EMAIL = 'chat-handler@example.com';

    private mixed $patronsBefore = null;

    protected function setUp(): void
    {
        parent::setUp();
        \assistant\corpus\setRoot(__DIR__ . '/../fixtures/assistant');
        $this->patronsBefore = \cache\get(\cache\Type::Patronite, '');
        $this->setPatrons([self::EMAIL => true]); // niepusty cache patronów = test offline
    }

    protected function tearDown(): void
    {
        ChatClient::set(null);
        \assistant\corpus\setRoot(null);
        \cache\delete(\cache\Type::Patronite, '');
        if ($this->patronsBefore) \cache\set(\cache\Type::Patronite, '', $this->patronsBefore, 0, 60);
        parent::tearDown();
    }

    /** @param array<string, bool> $patrons email => aktywny */
    private function setPatrons(array $patrons): void
    {
        $patrons += ['someone-else@example.com' => true];
        \cache\set(\cache\Type::Patronite, '', array_map(
            fn(bool $active) => ['amount' => 5, 'note' => '', 'active' => $active], $patrons), 0, 60);
    }

    private function call(string $method, array $body = [], array $query = [], string $email = self::EMAIL): array
    {
        $user = new User();
        $user->data->email = $email;
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/chat')
            ->withAttribute('user', $user)->withParsedBody($body)->withQueryParams($query);
        $response = (new \ChatHandler())->$method($request, (new ResponseFactory())->createResponse(), []);
        return json_decode((string)$response->getBody(), true);
    }

    public function testSendThenHistoryThenUnreadThenClear(): void
    {
        ChatClient::set(new ClientFake([self::answer('Odpowiedź')]));
        $sent = $this->call('send', ['message' => 'Cześć']);
        $this->assertSame('Odpowiedź', $sent['message']['content']);

        \chat\notify(self::EMAIL, 'Nowy status zgłoszenia');
        $this->assertSame(1, $this->call('unread')['unread']);

        $history = $this->call('history');
        $this->assertSame(['user', 'assistant', 'notification'], array_column($history['messages'], 'role'));
        $this->assertSame(0, $this->call('unread')['unread']); // historia oznacza powiadomienia jako przeczytane

        $this->assertSame(3, $this->call('clear')['archived']);
        $this->assertSame([], $this->call('history')['messages']); // nowa rozmowa jest pusta…
        $this->assertSame(3, (int)\store\query("SELECT COUNT(*) FROM chat_messages WHERE user_email = '" . self::EMAIL . "' AND archived_at IS NOT NULL")->fetchColumn()); // …a stara zostaje w bazie
    }

    public function testUnreadReportsWhetherUserCanAttach(): void
    {
        $this->assertTrue($this->call('unread')['canAttach']);
        $this->setPatrons([self::EMAIL => false]); // były patron: czat tak, załączniki nie
        $this->assertFalse($this->call('unread')['canAttach']);
    }

    public function testFormerPatronCanChat(): void
    {
        $this->setPatrons([self::EMAIL => false]);
        ChatClient::set(new ClientFake([self::answer('Hej')]));
        $this->assertSame('Hej', $this->call('send', ['message' => 'Cześć'])['message']['content']);
        $this->assertSame(0, $this->call('unread')['unread']);
    }

    public function testNonPatronCanChatButNotAttach(): void
    {
        $outsider = 'not-a-patron@example.com';
        $user = new User();
        $user->data->email = $outsider;
        $this->assertTrue(\assistant\isAvailable($user));
        ChatClient::set(new ClientFake([self::answer('Hej')]));
        $this->assertSame('Hej', $this->call('send', ['message' => 'Cześć'], [], $outsider)['message']['content']);
        $this->assertFalse($this->call('unread', [], [], $outsider)['canAttach']);
        try {
            $this->call('send', ['message' => 'x', 'attachments' => [['name' => 'a.jpg', 'data' => 'data:image/jpeg;base64,AAAA']]], [], $outsider);
            $this->fail('oczekiwano 403 dla załącznika');
        } catch (\Exception $e) {
            $this->assertSame(403, $e->getCode());
            $this->assertStringContainsString('patronite', $e->getMessage());
        }
    }

    public function testUserWithoutEmailGets403(): void
    {
        foreach (['history' => [], 'unread' => [], 'send' => ['message' => 'Cześć'], 'clear' => []] as $method => $body) {
            try {
                $this->call($method, $body, [], '');
                $this->fail("$method: oczekiwano 403");
            } catch (\Exception $e) {
                $this->assertSame(403, $e->getCode(), $method);
            }
        }
    }

    public function testSendWithoutMessageIsMissingParam(): void
    {
        $this->expectException(\MissingParamException::class);
        $this->call('send', []);
    }

    public function testTooLongMessageSurfacesAs400(): void
    {
        try {
            $this->call('send', ['message' => str_repeat('a', CHAT_MAX_MESSAGE_CHARS + 1)]);
            $this->fail('oczekiwano wyjątku');
        } catch (\Exception $e) {
            $this->assertSame(400, $e->getCode());
        }
    }

    private static function answer(string $content): CreateResponse
    {
        return CreateResponse::fake(['output' => [['type' => 'message', 'id' => 'msg_1', 'status' => 'completed', 'role' => 'assistant',
            'content' => [['type' => 'output_text', 'text' => $content, 'annotations' => []]]]]], strategy: OverrideStrategy::Replace);
    }
}
