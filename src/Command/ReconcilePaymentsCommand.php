<?php
declare(strict_types=1);

namespace App\Command;

use App\Model\Entity\Pass;
use App\Payment\XenditException;
use App\Service\PassService;
use Cake\Command\Command;
use Cake\Console\Arguments;
use Cake\Console\ConsoleIo;
use Cake\Console\ConsoleOptionParser;
use Cake\I18n\DateTime;
use Cake\Log\Log;
use Throwable;

/**
 * Re-checks pending passes against Xendit and repairs anything the webhook
 * missed (a callback that never arrived, or one that failed every retry).
 *
 *   bin/cake reconcile_payments --dry-run     # report only, write nothing
 *   bin/cake reconcile_payments               # apply
 *
 * For each `pending` pass older than --min-age minutes (and newer than
 * --max-age hours), Xendit's invoice is fetched and applied with the same
 * rules as the webhook (App\Service\PassService): paid → granted, expired →
 * expired, still pending → left alone, mismatch → reported, not granted.
 * A pass whose invoice Xendit doesn't know about is marked `failed` once it is
 * older than --fail-after hours (checkout died before the invoice existed).
 *
 * `expired` passes created within --expired-max-age hours are re-checked too:
 * if Xendit now shows the invoice paid (a payment made right at expiry), the
 * pass is granted late. Otherwise they are left alone and only counted
 * (`expired_unpaid`) — an abandoned checkout is not a problem.
 *
 * Safe to run any time and repeatedly (every write is conditional on the pass
 * still having the status it was read with). Exits non-zero when anything
 * needs a human — Xendit unreachable, a mismatch, or an error — so a scheduler
 * can alert on it.
 */
class ReconcilePaymentsCommand extends Command
{
    /**
     * @param \Cake\Console\ConsoleOptionParser $parser Parser.
     * @return \Cake\Console\ConsoleOptionParser
     */
    protected function buildOptionParser(ConsoleOptionParser $parser): ConsoleOptionParser
    {
        return $parser
            ->setDescription('Re-check pending passes against Xendit and repair missed payments.')
            ->addOption('dry-run', ['boolean' => true, 'help' => 'Report what would change; write nothing.'])
            ->addOption('min-age', [
                'default' => '10',
                'help' => 'Skip passes younger than this many minutes (the webhook is probably still on its way).',
            ])
            ->addOption('max-age', [
                'default' => '168',
                'help' => 'Ignore passes older than this many hours.',
            ])
            ->addOption('expired-max-age', [
                'default' => '48',
                'help' => 'Re-check expired passes created within this many hours for a late payment.',
            ])
            ->addOption('fail-after', [
                'default' => '25',
                'help' => 'Mark a pass failed when Xendit has no invoice for it and it is older than this many hours.',
            ])
            ->addOption('limit', ['default' => '200', 'help' => 'Maximum passes to check in one run.']);
    }

    /**
     * @param \Cake\Console\Arguments $args Arguments.
     * @param \Cake\Console\ConsoleIo $io Console io.
     * @return int
     */
    public function execute(Arguments $args, ConsoleIo $io): int
    {
        $dryRun = (bool)$args->getOption('dry-run');
        $minAge = max(0, (int)$args->getOption('min-age'));
        $maxAge = max(1, (int)$args->getOption('max-age'));
        $expiredMaxAge = max(1, (int)$args->getOption('expired-max-age'));
        $failAfter = max(1, (int)$args->getOption('fail-after'));
        $limit = max(1, (int)$args->getOption('limit'));

        // Fail once, clearly, when Xendit can't be called at all (a cron
        // service started without the key), instead of one error per pass.
        if ((string)env('XENDIT_SECRET_KEY') === '') {
            $io->error('XENDIT_SECRET_KEY is not configured: nothing was checked.');

            return static::CODE_ERROR;
        }

        /** @var \App\Model\Table\PassesTable $passes */
        $passes = $this->fetchTable('Passes');
        $service = new PassService($passes);

        $now = new DateTime();
        /** @var list<\App\Model\Entity\Pass> $pending */
        $pending = $passes->find()
            ->where([
                'status' => 'pending',
                'created <=' => $now->subMinutes($minAge),
                'created >=' => $now->subHours($maxAge),
            ])
            ->orderBy(['created' => 'ASC'])
            ->limit($limit)
            ->all()
            ->toList();
        /** @var list<\App\Model\Entity\Pass> $expired */
        $expired = $passes->find()
            ->where([
                'status' => 'expired',
                'created >=' => $now->subHours($expiredMaxAge),
            ])
            ->orderBy(['created' => 'ASC'])
            ->limit($limit)
            ->all()
            ->toList();

        $io->out(sprintf(
            '%s%d pending pass(es) between %d min and %d h old.',
            $dryRun ? '[dry run] ' : '',
            count($pending),
            $minAge,
            $maxAge,
        ));
        $io->out(sprintf(
            '%d expired pass(es) from the last %d h re-checked for a late payment.',
            count($expired),
            $expiredMaxAge,
        ));

        if (count($pending) >= $limit || count($expired) >= $limit) {
            $io->warning("The --limit of {$limit} was reached; the rest is picked up on the next run.");
        }

        $counts = [];
        $needsAttention = 0;
        foreach (array_merge($pending, $expired) as $pass) {
            try {
                $result = $this->handle($pass, $service, $dryRun, $now->subHours($failAfter));
            } catch (XenditException $e) {
                $result = 'xendit_unreachable';
                $io->err("  pass {$pass->pass_id} ({$pass->external_id}): " . $e->getMessage());
            } catch (Throwable $e) {
                $result = 'error';
                $io->err("  pass {$pass->pass_id} ({$pass->external_id}): " . $e->getMessage());
            }

            $counts[$result] = ($counts[$result] ?? 0) + 1;
            if (in_array($result, [PassService::MISMATCH, 'xendit_unreachable', 'error'], true)) {
                $needsAttention++;
            }
            $quiet = in_array($result, [PassService::STILL_PENDING, PassService::EXPIRED_UNPAID], true);
            if (!$quiet) {
                $io->out("  pass {$pass->pass_id} ({$pass->external_id}): {$result}");
                if (!$dryRun) {
                    Log::info(
                        "[reconcile_payments] pass {$pass->pass_id} ({$pass->external_id}): {$result}",
                        ['scope' => 'payments'],
                    );
                }
            }
        }

        ksort($counts);
        $summary = [];
        foreach ($counts as $result => $n) {
            $summary[] = "{$result}={$n}";
        }
        $line = 'Done' . ($summary !== [] ? ': ' . implode(', ', $summary) : '') . '.';
        $io->out($line);
        if (!$dryRun) {
            // One heartbeat per live run, so a silent scheduler is noticeable.
            Log::info("[reconcile_payments] run finished. {$line}", ['scope' => 'payments']);
        }

        if ($needsAttention > 0) {
            $io->error("{$needsAttention} pass(es) need attention (see above).");

            return static::CODE_ERROR;
        }

        return static::CODE_SUCCESS;
    }

    /**
     * Checks one pass. In dry-run mode, reports the outcome without writing.
     *
     * @param \App\Model\Entity\Pass $pass The pass.
     * @param \App\Service\PassService $service Pass service.
     * @param bool $dryRun Whether to write.
     * @param \Cake\I18n\DateTime $failBefore Passes created before this, with no invoice, are failed.
     * @return string
     */
    private function handle(
        Pass $pass,
        PassService $service,
        bool $dryRun,
        DateTime $failBefore,
    ): string {
        $invoice = $service->fetchInvoice($pass);

        if ($pass->status === 'expired') {
            // Only a confirmed late payment matters; an expired pass is never
            // marked failed or closed again.
            if ($invoice === null) {
                return PassService::EXPIRED_UNPAID;
            }
            if ($dryRun) {
                return match ($service->decide($pass, $invoice)) {
                    PassService::GRANTED => 'would_grant_late',
                    PassService::MISMATCH => PassService::MISMATCH,
                    default => PassService::EXPIRED_UNPAID,
                };
            }

            return $service->applyInvoice($pass, $invoice);
        }

        if ($invoice === null) {
            $tooOld = $pass->created !== null && $pass->created->lessThan($failBefore);
            if (!$tooOld) {
                return PassService::INVOICE_NOT_FOUND;
            }

            return $dryRun ? 'would_fail' : $service->markFailed($pass);
        }

        if ($dryRun) {
            $decision = $service->decide($pass, $invoice);

            return match ($decision) {
                PassService::GRANTED => 'would_grant',
                PassService::EXPIRED => 'would_expire',
                default => $decision,
            };
        }

        return $service->applyInvoice($pass, $invoice);
    }
}
