<?php
declare(strict_types=1);

namespace Starclock;

use DateTimeImmutable;
use RuntimeException;
use Throwable;

final class DirectDelivery
{
    public function __construct(private Store $store, private MailPoetAdapter $source)
    {
    }

    public function process(array $plan, array $run, DateTimeImmutable $now): array
    {
        $transport = $this->source->transport;
        $start = hrtime(true);
        $clock = static fn(): int => $now->getTimestamp() + intdiv(hrtime(true) - $start, 1000000000);
        try {
            $this->store->assertExclusive($plan, $run);
            $this->store->guardHandoffs($plan, $run);
            $audience = $this->source->audience($plan['template_id'], $plan['approved']);
            $audience->guardOtherSends($run['occurrence']);
            $letter = new Letter($audience->mail);
            if ($run['state'] === 'claimed') {
                $run['remaining'] = $audience->snapshot($transport);
                $run['accepted'] = $run['excluded'] = 0;
                $run['total'] = count($run['remaining']);
                $run['state'] = 'delivering';
                $run = $this->store->writeRun($run);
            }
            if ($run['state'] !== 'delivering' || empty($run['remaining'])
                || $run['accepted'] + $run['excluded'] + count($run['remaining']) !== $run['total']) {
                throw new RuntimeException('Empfänger und bisherige Übergaben stimmen nicht überein.');
            }
            $limit = $this->store->remainingCapacity($clock());
            foreach (array_slice($run['remaining'], 0, $limit, true) as $id => $identity) {
                if ($clock() - $now->getTimestamp() >= 20) {
                    break;
                }
                $subscriber = $audience->recipient($id, $identity);
                $accepted = false;
                if ($subscriber !== null) {
                    $message = $letter->forSubscriber($subscriber);
                    if (!hash_equals($identity, Audience::identity($subscriber->getEmail()))) {
                        throw new RuntimeException('Empfänger nach Personalisierung verändert.');
                    }
                    $receipt = hash('sha256', implode('|', [$plan['template_id'], $run['occurrence'], $identity]));
                    $reserve = function () use ($plan, &$run, $clock, $id, $identity, $receipt): bool {
                        $latest = $this->source->audience($plan['template_id'], $plan['approved']);
                        $latest->guardOtherSends($run['occurrence']);
                        if (!$latest->eligible($id, $identity)) {
                            return false;
                        }
                        $time = $clock();
                        if ($time >= $run['expires_at']) {
                            throw new RuntimeException('Das Versandfenster ist abgelaufen.');
                        }
                        $this->store->assertExclusive($plan, $run);
                        $run['state'] = 'handing_over';
                        $run['receipt'] = $receipt;
                        $run = $this->store->writeRun($run);
                        $this->store->reserve($plan, $run, $receipt, $time);
                        return true;
                    };
                    $accepted = $transport->deliver($audience->mail, $plan['approved']['delivery'],
                        $subscriber->getEmail(), $message, $receipt, $reserve);
                    if ($accepted) {
                        $this->store->acknowledge($receipt);
                    }
                }
                $this->store->assertExclusive($plan, $run);
                unset($run['remaining'][$id]);
                $run[$accepted ? 'accepted' : 'excluded']++;
                $run['state'] = $run['remaining'] ? 'delivering' : ($run['accepted'] ? 'accepted' : 'suppressed');
                $run = $this->store->writeRun($run);
            }
            return $run;
        } catch (Throwable $failure) {
            $error = $failure::class === RuntimeException::class && str_starts_with($failure->getFile(), __DIR__ . '/')
                ? $failure : new RuntimeException('Versand unterbrochen. Daten, SMTP-Zugang und letzte Annahme prüfen.');
            $current = $this->store->run($run['id']);
            $this->store->assertExclusive($plan, $current);
            $current['state'] = 'needs_review';
            $current['message'] = $error->getMessage();
            $this->store->writeRun($current);
            throw $error;
        } finally {
            $transport->close();
        }
    }
}
