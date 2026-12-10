<?php

declare(strict_types=1);

namespace SixMm\Shared\Cms;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Throwable;

class TranslationWorker
{
    private TranslationService $s;
    private GoogleTranslationClient $google;

    public function __construct(?TranslationService $service = null, ?GoogleTranslationClient $google = null)
    {
        $this->s = $service ?? new TranslationService();
        $this->google = $google ?? new GoogleTranslationClient();
    }

    public function run(int $limit, int $seconds): array
    {
        $processed = 0;
        $start = microtime(true);
        while ($processed < $limit && microtime(true) - $start < $seconds) {
            $items = $this->claimBatch(min($limit - $processed, GoogleTranslationClient::MAX_TEXTS));
            if (!$items) {
                break;
            }
            $first = $items[0];
            $error = null;
            $texts = [];
            try {
                $setting = $this->s->connection()->table('cms.translation_settings')->where('id', $first->setting_id)->first();
                if (!$setting) throw new \RuntimeException('GOOGLE_CREDENTIAL_MISSING');
                $texts = $this->google->withApiKey((new TranslationCredential())->resolve($setting))
                    ->translateBatch(array_column($items, 'source_text_snapshot'), $first->source_locale, $first->target_locale, $first->field_name === 'body_html', (int) $first->request_timeout_seconds);
            } catch (Throwable $e) {
                $error = preg_match('/^(GOOGLE_[A-Z0-9_]+|SOURCE_TOO_LONG)$/D', $e->getMessage()) ? $e->getMessage() : 'TRANSLATION_FAILED';
            }
            foreach ($items as $index => $item) {
                $this->finish($item, $texts[$index] ?? null, $error);
                $processed++;
            }
        }
        return ['processed' => $processed];
    }

    public function claim(): ?object
    {
        return $this->claimBatch(1)[0] ?? null;
    }

    private function eligibleItems(): Builder
    {
        $db = $this->s->connection();
        return $db->table('cms.translation_job_items as i')->join('cms.translation_jobs as j', 'j.id', '=', 'i.job_id')->whereIn('j.status', ['queued', 'running'])->where(function (Builder $q): void {
            $q->where('i.status', 'queued')->orWhere(function (Builder $q): void {
                $q->where('i.status', 'failed')->whereNotNull('i.next_attempt_at')->where('i.next_attempt_at', '<=', now());
            })->orWhere(function (Builder $q): void {
                $q->where('i.status', 'running')->where('i.lease_until', '<=', now());
            });
        })->orderBy('i.id');
    }

    private function claimBatch(int $limit): array
    {
        $db = $this->s->connection();
        $candidates = $this->eligibleItems()->limit(50)->get(['i.id', 'i.space_id', 'i.job_id']);
        foreach ($candidates as $candidate) {
            $claimed = $db->transaction(function () use ($db, $candidate, $limit): array {
                $job = $db->table('cms.translation_jobs')->where('space_id', $candidate->space_id)->where('id', $candidate->job_id)->first();
                if (!$job || !in_array($job->status, ['queued', 'running'], true)) {
                    return [];
                }
                $space = $this->s->jobSpace($job, true);
                $eligible = $this->eligibleItems()->where('i.space_id', $candidate->space_id)->where('i.job_id', $job->id)
                    ->lock('FOR UPDATE OF i SKIP LOCKED');
                $first = (clone $eligible)->where('i.id', $candidate->id)->first(['i.*']);
                if (!$first) return [];
                $setting = $db->table('cms.translation_settings')->where('id', $job->setting_id)->first();
                // A worker token leases one provider request, which may contain several items.
                $running = $db->table('cms.translation_job_items as i')->join('cms.translation_jobs as j', 'j.id', '=', 'i.job_id')
                    ->where('j.setting_id', $job->setting_id)->where('i.status', 'running')->where('i.lease_until', '>', now())
                    ->distinct()->count('i.worker_token');
                if ($setting && $running >= $setting->concurrency_limit) return [];

                $token = (string) Str::uuid();
                if (!$this->leaseItem($first, $job, $space, $setting, $token)) return [];
                $items = [$first];
                // Budget for the JSON wire representation, including escaped Unicode and quotes.
                $bytes = strlen(json_encode($first->source_text_snapshot, JSON_THROW_ON_ERROR));
                if ($limit > 1 && $bytes < GoogleTranslationClient::MAX_SOURCE_BYTES) {
                    $siblings = $eligible->where('i.id', '<>', $first->id)->where('i.target_locale', $first->target_locale)
                        ->where('i.field_name', $first->field_name === 'body_html' ? '=' : '<>', 'body_html')
                        ->limit($limit - 1)->get(['i.*']);
                    foreach ($siblings as $sibling) {
                        $size = 1 + strlen(json_encode($sibling->source_text_snapshot, JSON_THROW_ON_ERROR));
                        if ($bytes + $size > GoogleTranslationClient::MAX_SOURCE_BYTES) break;
                        if ($this->leaseItem($sibling, $job, $space, $setting, $token)) {
                            $items[] = $sibling;
                            $bytes += $size;
                        }
                    }
                }
                $db->table('cms.translation_jobs')->where('id', $job->id)->update(['status' => 'running', 'started_at' => $job->started_at ?: now(), 'updated_at' => now()]);
                return $items;
            });
            if ($claimed) return $claimed;
        }
        return [];
    }

    private function leaseItem(object $item, object $job, object $space, ?object $setting, string $token): bool
    {
        $db = $this->s->connection();
        // Operator-requested jobs remain valid when automatic translation is disabled.
        if (!$space->is_enabled || !$setting || (string) $space->translation_setting_id !== (string) $job->setting_id || $space->source_locale !== $job->source_locale || !in_array($item->target_locale, $this->s->targets($space), true) || $setting->provider !== 'google' || $setting->api_version !== 'v2') {
            $db->table('cms.translation_job_items')->where('id', $item->id)->update([
                'status' => 'skipped',
                'error_code' => 'CONFIGURATION_CHANGED',
                'finished_at' => now(),
                'updated_at' => now(),
                'lease_until' => null,
                'worker_token' => null,
                'next_attempt_at' => null,
            ]);
            $this->aggregate((int) $job->id);
            return false;
        }
        if ($item->attempt_count >= $setting->max_attempts) {
            $db->table('cms.translation_job_items')->where('id', $item->id)->update([
                'status' => 'failed',
                'error_code' => 'ATTEMPTS_EXHAUSTED',
                'finished_at' => now(),
                'updated_at' => now(),
                'lease_until' => null,
                'worker_token' => null,
                'next_attempt_at' => null,
            ]);
            $this->aggregate((int) $job->id);
            return false;
        }
        $kind = $item->category_id ? 'category' : 'content';
        $id = $item->category_id ?: $item->content_id;
        $entity = $this->currentEntity($space, $kind, $id);
        $unchanged = $entity && isset(TranslationCatalog::MODULES[$entity->module]);
        if ($unchanged) {
            $spec = TranslationCatalog::spec($entity->module, $kind);
            $unchanged = in_array($item->field_name, $spec['fields'], true) && TranslationCatalog::sourceHash((string) ($entity->{$item->field_name} ?? '')) === $item->source_hash;
            $target = $this->s->targetQuery($spec, (int) $space->id, (int) $id, $item->field_name, $item->target_locale)->first();
            $unchanged = $unchanged && (string) ($target->row_version ?? 0) === (string) $item->expected_target_version;
        }
        if (!$unchanged) {
            $db->table('cms.translation_job_items')->where('id', $item->id)->update([
                'status' => 'skipped',
                'error_code' => 'SOURCE_OR_TARGET_CHANGED',
                'finished_at' => now(),
                'updated_at' => now(),
                'lease_until' => null,
                'worker_token' => null,
                'next_attempt_at' => null,
            ]);
            $this->aggregate((int) $job->id);
            return false;
        }
        $db->table('cms.translation_job_items')->where('id', $item->id)->update([
            'status' => 'running',
            'attempt_count' => $item->attempt_count + 1,
            'lease_until' => now()->addSeconds($setting->request_timeout_seconds + 30),
            'worker_token' => $token,
            'next_attempt_at' => null,
            'updated_at' => now(),
        ]);
        $item->worker_token = $token;
        $item->setting_id = $job->setting_id;
        $item->attempt_count++;
        $item->source_locale = $job->source_locale;
        $item->request_timeout_seconds = $setting->request_timeout_seconds;
        $item->max_attempts = $setting->max_attempts;
        return true;
    }

    public function finish(object $item, ?string $text, ?string $error): void
    {
        $db = $this->s->connection();
        $db->transaction(function () use ($db, $item, $text, $error): void {
            $job = $db->table('cms.translation_jobs')->where('id', $item->job_id)->where('space_id', $item->space_id)->first();
            if (!$job) return;
            $space = $this->s->jobSpace($job, true);
            $locked = $db->table('cms.translation_job_items')->where('id', $item->id)->lockForUpdate()->first();
            if (!$locked || $locked->status !== 'running' || $locked->worker_token !== $item->worker_token || CarbonImmutable::parse($locked->lease_until)->isPast()) {
                return;
            }
            $actor = ['id' => null, 'name' => 'Google Translate', 'type' => 'system'];
            $result = [
                'worker_token' => null,
                'lease_until' => null,
                'updated_at' => now(),
                'next_attempt_at' => null,
            ];
            if ($error !== null) {
                $retryable = $error === 'GOOGLE_CONNECTION_FAILED' || $error === 'GOOGLE_HTTP_429' || preg_match('/^GOOGLE_HTTP_5\d\d$/D', $error);
                $retry = $retryable && $item->attempt_count < $item->max_attempts;
                $result += ['status' => 'failed', 'error_code' => $error, 'finished_at' => $retry ? null : now()];
                if ($retry) {
                    $result['next_attempt_at'] = now()->addSeconds(min(300, 15 * 2 ** ($item->attempt_count - 1)));
                }
            } else {
                $kind = $item->category_id ? 'category' : 'content';
                $id = $item->category_id ?: $item->content_id;
                $entity = $this->currentEntity($space, $kind, $id);
                $job = $db->table('cms.translation_jobs')->where('id', $item->job_id)->first();
                $setting = $job ? $db->table('cms.translation_settings')->where('id', $job->setting_id)->first() : null;
                $safe = $entity && $space->is_enabled && $space->source_locale === $item->source_locale && in_array($item->target_locale, $this->s->targets($space), true) && $setting && (string) $space->translation_setting_id === (string) $setting->id && isset(TranslationCatalog::MODULES[$entity->module]);
                if ($safe) {
                    $spec = TranslationCatalog::spec($entity->module, $kind);
                    $safe = in_array($item->field_name, $spec['fields'], true) && TranslationCatalog::sourceHash((string) ($entity->{$item->field_name} ?? '')) === $item->source_hash;
                    $q = $this->s->targetQuery($spec, (int) $space->id, (int) $id, $item->field_name, $item->target_locale);
                    $old = (clone $q)->lockForUpdate()->first();
                    $safe = $safe && (string) ($old->row_version ?? 0) === (string) $item->expected_target_version;
                }
                if (!$safe) {
                    $result += ['status' => 'skipped', 'error_code' => 'SOURCE_OR_TARGET_CHANGED', 'finished_at' => now()];
                } else {
                    try {
                        $clean = $this->s->normalize($item->field_name, (string) $text);
                    } catch (Throwable $e) {
                        $clean = null;
                    }
                    if ($clean === null) {
                        $result += ['status' => 'failed', 'error_code' => 'INVALID_TRANSLATION', 'finished_at' => now()];
                    } else {
                        $data = [
                            $spec['text'] => $clean,
                            'source_hash' => $item->source_hash,
                            'status' => 'ready',
                            'translation_method' => 'machine',
                            'row_version' => (int) ($old->row_version ?? 0) + 1,
                        ] + $this->s->audit($actor);
                        if ($old) {
                            $q->update($data);
                        } else {
                            $db->table('cms.' . $spec['translations'])->insert($data + ['space_id' => $space->id, $spec['fk'] => $id, 'locale' => $item->target_locale] + ($kind === 'content' ? ['field_name' => $item->field_name] : []) + $this->s->audit($actor, true));
                        }
                        $this->s->bump($space, $actor);
                        $result += ['status' => 'succeeded', 'finished_at' => now(), 'error_code' => null];
                    }
                }
            }
            $db->table('cms.translation_job_items')->where('id', $item->id)->update($result);
            $this->aggregate((int) $item->job_id);
        });
    }

    private function currentEntity(object $space, string $kind, int|string $id): ?object
    {
        $table = $kind === 'category' ? 'categories' : 'contents';
        $db = $this->s->connection();
        if ($this->s->usesSiteViews($space)) {
            return $db->table('cms.effective_'.$table)->where([
                'space_id'=>$space->id, 'storage_space_id'=>$space->id, 'storage_id'=>$id,
            ])->first();
        }
        return $db->table('cms.'.$table)->where(['space_id'=>$space->id, 'id'=>$id])->whereNull('deleted_at')->first();
    }

    private function aggregate(int $jobId): void
    {
        $db = $this->s->connection();
        $rows = $db->table('cms.translation_job_items')->where('job_id', $jobId)->get(['status', 'next_attempt_at']);
        $pending = $rows->contains(static fn (object $i): bool => in_array($i->status, ['queued', 'running'], true) || $i->status === 'failed' && $i->next_attempt_at !== null);
        $failed = $rows->where('status', 'failed')->count();
        $succeeded = $rows->where('status', 'succeeded')->count();
        $skipped = $rows->where('status', 'skipped')->count();
        $status = $pending ? 'running' : ($failed || $skipped ? $succeeded ? 'partial_failed' : 'failed' : 'succeeded');
        $db->table('cms.translation_jobs')->where('id', $jobId)->where('status', '<>', 'cancelled')->update(['status' => $status, 'updated_at' => now(), 'finished_at' => $pending ? null : now()]);
    }
}
