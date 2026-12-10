<?php
declare(strict_types=1);

namespace App\Controller\Api;

use App\Controller\AppController as BaseController;
use App\Payment\Plans;
use Cake\Event\EventInterface;
use Cake\Http\Response;
use Cake\I18n\DateTime;

/**
 * Base for the `/api/*` resource controllers (Topics, Questions).
 *
 * - **Reads** require a valid session (the same single-device check as every
 *   other signed-in endpoint) whose user holds an active access pass — the
 *   question bank is paid content and must not be scrapeable.
 *   No usable session → 401 `{reason: signed_out | signed_in_elsewhere}`;
 *   signed in without a pass → 403 `{reason: no_active_pass}`.
 * - There are **no writes**: content is loaded with `bin/cake import_questions`
 *   and the routes are read-only (H6), so no write action exists to reach.
 *
 * OPTIONS preflights never reach here — `CorsMiddleware` short-circuits them.
 */
class AppController extends BaseController
{
    /**
     * @param \Cake\Event\EventInterface $event The beforeFilter event.
     * @return \Cake\Http\Response|null A JSON 401/403 to halt dispatch, or null to continue.
     */
    public function beforeFilter(EventInterface $event): ?Response
    {
        parent::beforeFilter($event);

        $userId = $this->activeUserId();
        if ($userId === null) {
            return $this->json([
                'success' => false,
                'reason' => $this->sessionDenialReason,
                'message' => $this->sessionDenialReason === 'signed_in_elsewhere'
                    ? 'You signed in on another device.'
                    : 'Your session is no longer valid. Please sign in again.',
            ], 401);
        }

        if (!$this->hasActivePass($userId)) {
            return $this->json([
                'success' => false,
                'reason' => 'no_active_pass',
                'message' => 'An active pass is required to access reviewer content.',
            ], 403);
        }

        return null;
    }

    /**
     * 403 unless one of the user's active passes is on a plan that includes
     * the feature (\App\Payment\Plans::FEATURES). Call after the pass check
     * in beforeFilter(), from a controller's own beforeFilter().
     *
     * @param string $feature A key of \App\Payment\Plans::FEATURES.
     * @return \Cake\Http\Response|null A JSON 403 to halt dispatch, or null to continue.
     */
    protected function requireFeature(string $feature): ?Response
    {
        $userId = $this->activeUserId();
        if ($userId !== null && $this->planIdWithFeature($userId, $feature) !== null) {
            return null;
        }

        return $this->json([
            'success' => false,
            'reason' => 'plan_upgrade_required',
            'feature' => $feature,
            'message' => 'Your current plan does not include this feature. Upgrade to the 30-day or 90-day plan.',
        ], 403);
    }

    /**
     * The plan id of an active pass that includes the feature, or null.
     *
     * @param int $userId The signed-in user.
     * @param string $feature A key of \App\Payment\Plans::FEATURES.
     * @return string|null
     */
    protected function planIdWithFeature(int $userId, string $feature): ?string
    {
        $passes = $this->fetchTable('Passes')->find()
            ->where(['user_id' => $userId, 'status' => 'paid', 'expires_at >' => new DateTime()])
            ->all();
        foreach ($passes as $pass) {
            if (Plans::includes($feature, (string)$pass->plan_id)) {
                return (string)$pass->plan_id;
            }
        }

        return null;
    }

    /**
     * Whether the user has at least one paid, unexpired pass. Takes the id from
     * activeUserId(), never the session copy, so a stale session can't use it.
     */
    private function hasActivePass(int $userId): bool
    {
        return $this->fetchTable('Passes')->find()
            ->where([
                'user_id' => $userId,
                'status' => 'paid',
                'expires_at >' => new DateTime(),
            ])
            ->count() > 0;
    }
}
