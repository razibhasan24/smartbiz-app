<?php

namespace App\Services\Ledger;

use App\Models\JournalEntry;
use App\Support\BusinessContext;
use Carbon\Carbon;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Single gateway to the books. Entries are balanced, de-duplicated by (source, tag)
 * and never edited: corrections are mirror entries created by reverseSource().
 *
 * A line is ['account' => id, 'dr' => x] or ['account' => id, 'cr' => x], optional
 * 'party' => [type, id] and 'memo'.
 */
class Ledger
{
    public function post(string $sourceType, int $sourceId, string $tag, $date, array $lines, array $meta = []): ?JournalEntry
    {
        $date = Carbon::parse($date)->toDateString();
        $this->assertOpen($date);
        $lines = $this->clean($lines);
        if (!$lines) {
            return null;
        }
        $dr = round(array_sum(array_column($lines, 'debit')), 2);
        $cr = round(array_sum(array_column($lines, 'credit')), 2);
        if ($dr !== $cr) {
            throw new DomainException("Unbalanced entry for {$sourceType}#{$sourceId}/{$tag}: debit {$dr} vs credit {$cr}");
        }

        $biz = BusinessContext::requireBusinessId();
        $key = "{$sourceType}:{$sourceId}:{$tag}";
        $live = JournalEntry::where('dedupe_key', $key)->whereNull('reversed_at')->exists();
        if ($live) {
            throw new DomainException("Duplicate posting blocked: {$key}");
        }
        // a reversed key can be re-posted after an edit; give it a unique suffix
        $seq = JournalEntry::where('source_type', $sourceType)->where('source_id', $sourceId)->where('source_tag', $tag)->count();

        return DB::transaction(function () use ($biz, $sourceType, $sourceId, $tag, $date, $lines, $dr, $meta, $key, $seq) {
            $entry = JournalEntry::create([
                'business_id' => $biz,
                'branch_id' => $meta['branch_id'] ?? BusinessContext::branchId(),
                'entry_no' => $this->nextNo($biz, $meta['kind'] ?? 'journal'),
                'kind' => $meta['kind'] ?? 'journal',
                'entry_date' => $date,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'source_tag' => $tag,
                'dedupe_key' => $seq ? "{$key}#{$seq}" : $key,
                'total' => $dr,
                'narration' => $meta['narration'] ?? null,
                'reverses_id' => $meta['reverses_id'] ?? null,
                'created_by' => auth()->id(),
            ]);
            $entry->lines()->createMany($lines);
            return $entry;
        });
    }

    /** Mirror every live entry of a document (debit<->credit). Returns number reversed. */
    public function reverseSource(string $sourceType, int $sourceId, string $reason): int
    {
        $entries = JournalEntry::where('source_type', $sourceType)->where('source_id', $sourceId)
            ->whereNull('reversed_at')->whereNull('reverses_id')->with('lines')->lockForUpdate()->get();
        foreach ($entries as $e) {
            $this->assertOpen($e->entry_date->toDateString());
            $mirror = $e->lines->map(fn ($l) => [
                'account_id' => $l->account_id, 'party_type' => $l->party_type, 'party_id' => $l->party_id,
                'debit' => $l->credit, 'credit' => $l->debit, 'memo' => "Reversal of {$e->entry_no}",
            ])->all();
            $rev = JournalEntry::create([
                'business_id' => $e->business_id, 'branch_id' => $e->branch_id,
                'entry_no' => $this->nextNo($e->business_id, $e->kind), 'kind' => $e->kind,
                'entry_date' => $e->entry_date, 'source_type' => $sourceType, 'source_id' => $sourceId,
                'source_tag' => $e->source_tag, 'dedupe_key' => "rev:{$e->id}", 'total' => $e->total,
                'narration' => "Reversal of {$e->entry_no}: {$reason}", 'reverses_id' => $e->id, 'created_by' => auth()->id(),
            ]);
            $rev->lines()->createMany($mirror);
            $e->update(['reversed_at' => now()]);
        }
        return $entries->count();
    }

    /** Balance of one account (debit - credit), optionally for one party and up to a date. */
    public function balance(int $accountId, ?array $party = null, $upTo = null): float
    {
        $q = DB::table('journal_lines as l')->join('journal_entries as e', 'e.id', '=', 'l.journal_entry_id')
            ->where('e.business_id', BusinessContext::requireBusinessId())->where('l.account_id', $accountId);
        if ($party) {
            $q->where('l.party_type', $party[0])->where('l.party_id', $party[1]);
        }
        if ($upTo) {
            $q->where('e.entry_date', '<=', Carbon::parse($upTo)->toDateString());
        }
        return round((float) $q->sum(DB::raw('l.debit - l.credit')), 2);
    }

    private function clean(array $lines): array
    {
        $out = [];
        foreach ($lines as $l) {
            $dr = round((float) ($l['dr'] ?? 0), 2);
            $cr = round((float) ($l['cr'] ?? 0), 2);
            if ($dr < 0 || $cr < 0) {
                throw new DomainException('Negative journal amount.');
            }
            if ($dr == 0 && $cr == 0) {
                continue;
            }
            $out[] = ['account_id' => $l['account'], 'party_type' => $l['party'][0] ?? null, 'party_id' => $l['party'][1] ?? null,
                'debit' => $dr, 'credit' => $cr, 'memo' => $l['memo'] ?? null];
        }
        return $out;
    }

    private function assertOpen(string $date): void
    {
        $lock = DB::table('settings')->where('business_id', BusinessContext::requireBusinessId())->where('key', 'books.locked_until')->value('value');
        if ($lock && $date <= $lock) {
            throw new DomainException("Books are locked up to {$lock}.");
        }
    }

    private function nextNo(int $biz, string $kind): string
    {
        $prefix = strtoupper(substr($kind, 0, 2)) . '-';
        $n = DB::table('journal_entries')->where('business_id', $biz)->where('kind', $kind)->lockForUpdate()->count() + 1;
        return $prefix . str_pad((string) $n, 6, '0', STR_PAD_LEFT);
    }
}
