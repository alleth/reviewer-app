<?php
declare(strict_types=1);

namespace App\Test\TestCase\Http;

use App\Test\TestSuite\ApiTestTrait;
use Cake\Core\Configure;
use Cake\Datasource\ConnectionManager;
use Cake\Http\Session;
use Cake\Http\Session\DatabaseSession;
use Cake\ORM\Locator\TableLocator;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Verifies CakePHP 5 DatabaseSession configuration, schema, persistence
 * lifecycle (write, read, overwrite, destroy, expiry GC), and auth flow
 * compatibility when `Session.defaults` is `database`.
 */
class DatabaseSessionTest extends TestCase
{
    use ApiTestTrait;
    use IntegrationTestTrait;

    /**
     * @var list<string>
     */
    protected array $fixtures = [
        'app.Sessions',
        'app.Users',
        'app.AuthCodes',
        'app.LoginEvents',
        'app.RateLimits',
        'app.Passes',
    ];

    /** Plaintext of the bcrypt digest stored for user 1 in UsersFixture. */
    private const PASSWORD = 'Password123';

    protected function tearDown(): void
    {
        $this->restoreEnv();
        parent::tearDown();
    }

    /**
     * The sessions migration creates the expected columns, primary key, and
     * expires index for CakePHP's DatabaseSession handler.
     */
    public function testSessionsTableSchemaMatchesCakeDatabaseSession(): void
    {
        /** @var \Cake\Database\Connection $connection */
        $connection = ConnectionManager::get('test');
        $schema = $connection->getSchemaCollection()->describe('sessions');

        $this->assertSame(['id'], $schema->getPrimaryKey());
        foreach (['id', 'created', 'modified', 'data', 'expires'] as $column) {
            $this->assertTrue($schema->hasColumn($column), "Missing column {$column}");
        }

        $idColumn = $schema->getColumn('id');
        $this->assertNotNull($idColumn);
        $this->assertSame(40, $idColumn['length']);
        $this->assertFalse($idColumn['null']);

        $expiresIndex = $schema->getIndex('sessions_expires');
        $this->assertNotNull($expiresIndex);
        $this->assertSame(['expires'], $expiresIndex['columns']);
    }

    /**
     * App config selects database sessions while keeping the existing cookie
     * name, timeout, SameSite=Lax, Secure, and HttpOnly settings intact.
     */
    public function testSessionCreateConfiguresDatabaseEngineWithCookieFlagsIntact(): void
    {
        $config = Configure::read('Session');

        $this->assertSame('database', $config['defaults'] ?? null);
        $this->assertArrayNotHasKey('cookie', $config);
        $this->assertArrayNotHasKey('timeout', $config);
        $this->assertSame('Lax', $config['ini']['session.cookie_samesite'] ?? null);
        $this->assertSame(1, $config['ini']['session.cookie_secure'] ?? null);
        $this->assertSame(1, $config['ini']['session.cookie_httponly'] ?? null);

        $session = Session::create($config);
        $this->assertInstanceOf(DatabaseSession::class, $session->engine());
    }

    /**
     * Application::bootstrap() disables fallback table classes in non-CLI web
     * requests. DatabaseSession must still resolve the `sessions` table cleanly.
     */
    public function testDatabaseSessionWorksWhenFallbackTableClassesAreDisabled(): void
    {
        $strictLocator = (new TableLocator())->allowFallbackClass(false);
        $handler = new DatabaseSession(['tableLocator' => $strictLocator]);
        $handler->setTimeout(1440);

        $sid = bin2hex(random_bytes(20));
        $payload = 'Auth|a:1:{s:5:"token";s:8:"abc12345";}';

        $this->assertTrue($handler->write($sid, $payload));
        $this->assertSame($payload, $handler->read($sid));
        $this->assertTrue($handler->destroy($sid));
        $this->assertSame('', $handler->read($sid));
    }

    /**
     * Written session payloads persist in the database across separate handler
     * instances (simulating a fresh container after redeploy), overwrite cleanly
     * on update, and return empty string for missing IDs.
     */
    public function testWriteReadOverwriteAndMissingSession(): void
    {
        $writer = new DatabaseSession();
        $writer->setTimeout(1440);

        $sid = bin2hex(random_bytes(20));
        $initial = serialize([
            'Auth' => ['User' => ['user_id' => 1], 'token' => 'tok-initial'],
            'Practice' => ['served' => [1, 2, 3]],
        ]);

        $this->assertTrue($writer->open('', 'PHPSESSID'));
        $this->assertTrue($writer->write($sid, $initial));
        $this->assertTrue($writer->close());

        // A brand-new handler reads the persisted payload from the DB.
        $reader = new DatabaseSession();
        $this->assertSame($initial, $reader->read($sid));
        $this->assertSame('', $reader->read(bin2hex(random_bytes(20))));
        $this->assertFalse($writer->write('', 'ignored'));

        // Overwriting the same session ID updates the row in place.
        $updated = serialize([
            'Auth' => ['User' => ['user_id' => 1], 'token' => 'tok-rotated'],
            'Practice' => ['served' => [1, 2, 3, 4]],
        ]);
        $this->assertTrue($writer->write($sid, $updated));
        $this->assertSame($updated, $reader->read($sid));

        $sessions = $this->getTableLocator()->get('Sessions', ['allowFallbackClass' => true]);
        $this->assertSame(1, $sessions->find()->where(['id' => $sid])->count());
    }

    /**
     * Destroying a session deletes only that session row from the database.
     */
    public function testDestroyRemovesOnlyTargetSession(): void
    {
        $handler = new DatabaseSession();
        $handler->setTimeout(1440);

        $sidOne = bin2hex(random_bytes(20));
        $sidTwo = bin2hex(random_bytes(20));

        $this->assertTrue($handler->write($sidOne, 'session-one'));
        $this->assertTrue($handler->write($sidTwo, 'session-two'));

        $this->assertTrue($handler->destroy($sidOne));

        $this->assertSame('', $handler->read($sidOne));
        $this->assertSame('session-two', $handler->read($sidTwo));
    }

    /**
     * Garbage collection removes expired sessions while leaving active ones.
     */
    public function testGcDeletesOnlyExpiredSessions(): void
    {
        $handler = new DatabaseSession();

        $expiredId = bin2hex(random_bytes(20));
        $activeId = bin2hex(random_bytes(20));

        $handler->setTimeout(-60);
        $this->assertTrue($handler->write($expiredId, 'expired-payload'));

        $handler->setTimeout(3600);
        $this->assertTrue($handler->write($activeId, 'active-payload'));

        $removed = $handler->gc(1440);

        $this->assertSame(1, $removed);
        $this->assertSame('', $handler->read($expiredId));
        $this->assertSame('active-payload', $handler->read($activeId));
    }

    /**
     * Login, single-device session token checks, CSRF middleware, and logout
     * stay green with `Session.defaults => 'database'`.
     */
    public function testAuthSingleDeviceAndCsrfFlowsStayGreenWithDatabaseSessionsConfigured(): void
    {
        $this->assertSame('database', Configure::read('Session.defaults'));

        // CSRF gate rejects state-changing requests without the AJAX header.
        $this->post('/api/login', ['user_name' => 'janedelacruz', 'user_pass' => self::PASSWORD]);
        $this->assertResponseCode(403);

        // Valid login establishes Auth.User + single-device Auth.token.
        $this->asAjax();
        $this->post('/api/login', ['user_name' => 'janedelacruz', 'user_pass' => self::PASSWORD]);
        $this->assertResponseOk();
        $body = $this->responseJson();
        $this->assertTrue($body['success']);

        $users = $this->getTableLocator()->get('Users');
        $user = $users->get(1);
        $this->assertNotEmpty($user->session_token);
        $this->assertSession($user->session_token, 'Auth.token');

        // Session check confirms logged-in user when token matches.
        $this->session(['Auth' => ['User' => $user, 'token' => $user->session_token]]);
        $this->get('/api/session');
        $this->assertResponseOk();
        $this->assertTrue($this->responseJson()['loggedIn']);

        // Rotating session_token (another device logged in) invalidates this session.
        $oldToken = $user->session_token;
        $user->session_token = bin2hex(random_bytes(20));
        $users->saveOrFail($user);

        $this->session(['Auth' => ['User' => $user, 'token' => $oldToken]]);
        $this->get('/api/session');
        $this->assertResponseOk();
        $sessionBody = $this->responseJson();
        $this->assertFalse($sessionBody['loggedIn']);
        $this->assertSame('signed_in_elsewhere', $sessionBody['reason']);

        // Logout clears the active session.
        $this->loginAs(1);
        $this->asAjax();
        $this->post('/api/logout');
        $this->assertResponseOk();
        $this->assertTrue($this->responseJson()['success']);
        $this->assertSessionNotHasKey('Auth.User');
    }
}
