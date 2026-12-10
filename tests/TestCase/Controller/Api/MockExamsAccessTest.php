<?php
declare(strict_types=1);

namespace App\Test\TestCase\Controller\Api;

use App\Payment\Plans;
use App\Test\TestSuite\ApiTestTrait;
use Cake\I18n\DateTime;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;

/**
 * Mock exams are a 30-day / 90-day feature: the generic "any active pass"
 * check is not enough (see Plans::FEATURES, GET /api/mock-exams/access).
 *
 * @uses \App\Controller\Api\MockExamsController
 */
class MockExamsAccessTest extends TestCase
{
    use ApiTestTrait;
    use IntegrationTestTrait;

    /**
     * @var list<string>
     */
    protected array $fixtures = [
        'app.Users',
        'app.Passes',
    ];

    private const URL = '/api/mock-exams/access';

    /**
     * @param string $plan Plan id.
     * @param array<string, mixed> $fields Overrides.
     */
    private function givePass(string $plan, array $fields = []): void
    {
        $passes = $this->getTableLocator()->get('Passes');
        $passes->saveOrFail($passes->newEntity($fields + [
            'user_id' => 1,
            'reviewer' => 'civil-service',
            'plan_id' => $plan,
            'amount' => '149.00',
            'currency' => 'PHP',
            'external_id' => 'cp_test_' . bin2hex(random_bytes(6)),
            'status' => 'paid',
            'paid_at' => new DateTime('-1 day'),
            'expires_at' => new DateTime('+6 days'),
        ], ['accessibleFields' => ['*' => true]]));
    }

    private function fetch(): void
    {
        $this->loginAs(1);
        $this->asAjax();
        $this->get(self::URL);
    }

    public function testThePlanTableMatchesThePricingPage(): void
    {
        $this->assertFalse(Plans::includes('mock_exams', '7-day'));
        $this->assertTrue(Plans::includes('mock_exams', '30-day'));
        $this->assertTrue(Plans::includes('mock_exams', '90-day'));
        $this->assertFalse(Plans::includes('mock_exams', 'unknown'));
        $this->assertFalse(Plans::includes('no_such_feature', '90-day'));
    }

    public function testSignedOutIs401(): void
    {
        $this->asAjax();
        $this->get(self::URL);

        $this->assertResponseCode(401);
    }

    public function testNoPassIsTheGenericNoActivePass(): void
    {
        $this->fetch();

        $this->assertResponseCode(403);
        $this->assertSame('no_active_pass', $this->responseJson()['reason'] ?? null);
    }

    public function testASevenDayPassIsToldToUpgrade(): void
    {
        $this->givePass('7-day');

        $this->fetch();

        $this->assertResponseCode(403);
        $json = $this->responseJson();
        $this->assertSame('plan_upgrade_required', $json['reason'] ?? null);
        $this->assertSame('mock_exams', $json['feature'] ?? null);
    }

    public function testThirtyAndNinetyDayPassesGetIn(): void
    {
        foreach (['30-day', '90-day'] as $plan) {
            $this->getTableLocator()->get('Passes')->deleteAll([]);
            $this->givePass($plan);

            $this->fetch();

            $this->assertResponseOk($plan);
            $this->assertSame($plan, $this->responseJson()['data']['planId'] ?? null);
        }
    }

    public function testAnExpiredLongPassDoesNotCount(): void
    {
        $this->givePass('90-day', ['expires_at' => new DateTime('-1 minute')]);
        $this->givePass('7-day');

        $this->fetch();

        $this->assertResponseCode(403);
        $this->assertSame('plan_upgrade_required', $this->responseJson()['reason'] ?? null);
    }
}
