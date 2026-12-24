<?php

namespace App\Support;

use App\Models\Campaign;
use App\Models\CampaignRecipient;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Natijalarni ABONENT bo‘yicha guruhlab, sahifalab qaytaradi.
 *
 * Bitta abonentning har bir raqami campaign_recipients da alohida qator.
 * Filtr va sahifalash esa abonent darajasida bo‘lishi kerak, aks holda
 * bitta abonent ham "javob berdi", ham "javob bermadi" filtrida chiqadi
 * va raqamlari turli sahifalarga bo‘linib ketadi.
 *
 * Abonent holati:
 *   answered      - raqamlaridan biri javob berdi (suhbat ketayotgan bo‘lsa ham)
 *   active        - hali javob yo‘q, lekin navbatda yoki jiringlayapti
 *   not_answered  - hech qaysi raqam javob bermadi, urinishlar tugagan
 */
class RecipientGroups
{
    public const FILTERS = ['answered', 'not_answered', 'active'];

    private const COLUMNS = [
        'id', 'campaign_id', 'subscriber_id', 'name', 'group_name', 'phone',
        'phone_order', 'attempt', 'max_attempts', 'status', 'sip_reason',
        'error_message', 'started_at', 'answered_at', 'finished_at',
        'next_attempt_at', 'duration', 'played', 'created_at',
    ];

    // Abonent kaliti: subscriber_id bor bo‘lsa shu, aks holda (abonent o‘chirilgan) qatorning o‘zi
    private const SKEY = 'COALESCE(subscriber_id, 0)';
    private const RKEY = 'CASE WHEN subscriber_id IS NULL THEN id ELSE 0 END';

    private const ANSWERED = "MAX(CASE WHEN status = 'answered' THEN 1 ELSE 0 END)";
    private const OPEN = "MAX(CASE WHEN status IN ('pending', 'ringing') THEN 1 ELSE 0 END)";

    /**
     * @param Builder $base        campaign_id / qidiruv kabi filtrlar qo‘llangan so‘rov
     * @param string|null $status  answered | not_answered | active | null (hammasi)
     * @param bool $newestFirst    true: yangilari tepada (natijalar), false: ID tartibida
     */
    public static function paginate(
        Builder $base,
        ?string $status,
        bool $newestFirst,
        int $perPage
    ): LengthAwarePaginator {
        $groups = (clone $base)->toBase()
            ->selectRaw('campaign_id, ' . self::SKEY . ' AS skey, ' . self::RKEY . ' AS rkey')
            ->selectRaw('MIN(id) AS first_id, MAX(id) AS last_id')
            ->selectRaw(self::ANSWERED . ' AS has_answered, ' . self::OPEN . ' AS is_open')
            ->groupBy('campaign_id', DB::raw(self::SKEY), DB::raw(self::RKEY));

        match ($status) {
            'answered' => $groups->havingRaw(self::ANSWERED . ' = 1'),
            'not_answered' => $groups->havingRaw(self::ANSWERED . ' = 0 AND ' . self::OPEN . ' = 0'),
            'active' => $groups->havingRaw(self::ANSWERED . ' = 0 AND ' . self::OPEN . ' = 1'),
            default => null,
        };

        $newestFirst
            ? $groups->orderByDesc('last_id')
            : $groups->orderBy('first_id');

        $paginator = $groups->paginate($perPage);
        $rows = $paginator->getCollection();

        if ($rows->isEmpty()) {
            return $paginator;
        }

        $items = self::loadItems($rows);

        $campaignNames = Campaign::whereIn('id', $rows->pluck('campaign_id')->unique())
            ->pluck('name', 'id');

        return $paginator->setCollection(
            $rows->map(function ($g) use ($items, $campaignNames) {
                $key = "{$g->campaign_id}:{$g->skey}:{$g->rkey}";
                $list = $items[$key] ?? collect();
                $first = $list->first();

                return [
                    'key' => $key,
                    'campaign_id' => (int) $g->campaign_id,
                    'campaign' => [
                        'id' => (int) $g->campaign_id,
                        'name' => $campaignNames[$g->campaign_id] ?? null,
                    ],
                    'subscriber_id' => (int) $g->skey ?: null,
                    'name' => $first?->name,
                    'group_name' => $first?->group_name,
                    'status' => (int) $g->has_answered === 1
                        ? 'answered'
                        : ((int) $g->is_open === 1 ? 'active' : 'not_answered'),
                    'items' => $list->values(),
                ];
            })
        );
    }

    /**
     * Sahifadagi abonentlarning BARCHA raqamlari (qidiruv filtri qo‘llanmaydi:
     * abonent topilgan bo‘lsa, uning ikkala raqami ham ko‘rinadi).
     */
    private static function loadItems($rows)
    {
        $rowIds = $rows->pluck('rkey')->map(fn ($v) => (int) $v)->filter()->values()->all();

        $query = CampaignRecipient::query()
            ->select(self::COLUMNS)
            ->where(function ($q) use ($rows, $rowIds) {
                foreach ($rows->groupBy('campaign_id') as $campaignId => $campaignGroups) {
                    $subscriberIds = $campaignGroups->pluck('skey')
                        ->map(fn ($v) => (int) $v)->filter()->values()->all();

                    if ($subscriberIds) {
                        $q->orWhere(fn ($w) => $w
                            ->where('campaign_id', $campaignId)
                            ->whereIn('subscriber_id', $subscriberIds));
                    }
                }

                if ($rowIds) {
                    $q->orWhereIn('id', $rowIds);
                }
            })
            ->orderBy('id')
            ->get();

        return $query->groupBy(function (CampaignRecipient $item) {
            $skey = (int) ($item->subscriber_id ?? 0);
            $rkey = $item->subscriber_id ? 0 : $item->id;

            return "{$item->campaign_id}:{$skey}:{$rkey}";
        });
    }
}
