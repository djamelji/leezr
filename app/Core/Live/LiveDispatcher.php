<?php

namespace App\Core\Live;

use Illuminate\Support\Facades\DB;

/**
 * ADR-868 — fans committed events out to every registered consumer, in sequence order, at least once, each consumer
 * exactly once per event (event_consumptions unique). An event is marked dispatched when all consumers succeeded.
 * A failing consumer leaves the event pending for the sweeper; other consumers are not replayed.
 */
final class LiveDispatcher
{
    /** @var class-string<LiveConsumer>[] */
    private static array $consumers = [];

    public static function register(string $consumerClass): void
    {
        if (! in_array($consumerClass, self::$consumers, true)) {
            self::$consumers[] = $consumerClass;
        }
    }

    /** @return class-string<LiveConsumer>[] */
    public static function consumers(): array
    {
        return self::$consumers;
    }

    public function dispatchCompany(int $companyId, int $limit = 500): int
    {
        $events = DomainEvent::where('company_id', $companyId)->whereNull('dispatched_at')->orderBy('seq')->limit($limit)->get();
        foreach ($events as $event) {
            $this->dispatch($event);
        }

        return $events->count();
    }

    public function dispatch(DomainEvent $event): bool
    {
        $allOk = true;
        foreach (self::$consumers as $class) {
            $consumer = app($class);
            $done = DB::table('event_consumptions')->where('domain_event_id', $event->id)->where('consumer', $consumer->key())->exists();
            if ($done) {
                continue;
            }
            try {
                $consumer->handle($event);
                DB::table('event_consumptions')->insertOrIgnore(['domain_event_id' => $event->id, 'consumer' => $consumer->key(), 'processed_at' => now()]);
            } catch (\Throwable $e) {
                $allOk = false;
                report($e);
            }
        }
        if ($allOk) {
            $event->forceFill(['dispatched_at' => now()])->save();
        }

        return $allOk;
    }
}
