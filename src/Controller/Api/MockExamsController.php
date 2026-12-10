<?php
declare(strict_types=1);

namespace App\Controller\Api;

use Cake\Event\EventInterface;
use Cake\Http\Response;

/**
 * Mock exams, available on the 30-day and 90-day plans only (the pricing page
 * excludes them from the 7-day pass). Every action here is gated by
 * beforeFilter(): session, then an active pass (Api\AppController), then a
 * plan that includes the feature, so a 7-day holder can't reach any mock-exam
 * endpoint added later by calling it directly.
 */
class MockExamsController extends AppController
{
    /**
     * @param \Cake\Event\EventInterface $event The beforeFilter event.
     * @return \Cake\Http\Response|null
     */
    public function beforeFilter(EventInterface $event): ?Response
    {
        return parent::beforeFilter($event) ?? $this->requireFeature('mock_exams');
    }

    /**
     * GET /api/mock-exams/access — 200 with the qualifying plan, else the
     * 403 from beforeFilter (no pass: `no_active_pass`; 7-day: `plan_upgrade_required`).
     *
     * @return \Cake\Http\Response
     */
    public function access(): Response
    {
        $planId = $this->planIdWithFeature((int)$this->activeUserId(), 'mock_exams');

        return $this->json(['success' => true, 'data' => ['access' => true, 'planId' => $planId]]);
    }
}
