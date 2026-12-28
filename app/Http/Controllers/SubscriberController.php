<?php

namespace App\Http\Controllers;

use App\Models\Subscriber;
use App\Models\SubscriberGroup;
use App\Models\SubscriberPhone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SubscriberController extends Controller
{
    /**
     * Abonentlar ro'yxati.
     *
     * - `page` yoki `per_page` berilsa: SAHIFALANGAN javob, kategoriya bo'yicha tartiblangan
     *   (kategoriya yo'li, keyin ism). Abonentlar sahifasi shuni ishlatadi.
     * - Berilmasa: eski rejim, hammasi bitta javobda (ism bo'yicha).
     *
     * Filtrlar: search (ism yoki telefon), group_id (ichki kategoriyalari bilan), enabled.
     */
    public function index(Request $request)
    {
        $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);

        $query = Subscriber::query()
            ->with([
                'group.parent',
                'phones',
            ]);

        if ($request->filled('search')) {
            $search = trim($request->input('search'));

            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhereHas('phones', function ($phoneQuery) use ($search) {
                        $phoneQuery->where(
                            'phone',
                            'like',
                            "%{$search}%"
                        );
                    });
            });
        }

        if ($request->filled('group_id')) {
            $query->whereIn(
                'subscriber_group_id',
                SubscriberGroup::withDescendantIds([(int) $request->input('group_id')])
            );
        }

        if ($request->has('enabled')) {
            $query->where(
                'enabled',
                filter_var(
                    $request->input('enabled'),
                    FILTER_VALIDATE_BOOLEAN
                )
            );
        }

        if ($request->has('page') || $request->has('per_page')) {
            // Kategoriyasizlar oxirida, qolganlari kategoriya yo'li tartibida
            $query->orderByRaw('subscriber_group_id IS NULL');

            $groupOrder = $this->groupOrderIds();

            if ($groupOrder) {
                $query->orderByRaw('FIELD(subscriber_group_id, ' . implode(',', $groupOrder) . ')');
            }

            $paginator = $query
                ->orderBy('name')
                ->orderBy('id')
                ->paginate((int) $request->input('per_page', 50));

            return response()->json(
                array_merge(['success' => true], $paginator->toArray())
            );
        }

        return response()->json([
            'success' => true,
            'data' => $query->orderBy('name')->get(),
        ]);
    }

    /**
     * Kategoriya ID lari to'liq yo'l (Student → 1-kurs → 101) bo'yicha tartiblangan:
     * ota kategoriya o'z ichki kategoriyalaridan oldin, raqamlar "tabiiy" tartibda (2 < 10).
     */
    private function groupOrderIds(): array
    {
        $groups = SubscriberGroup::query()
            ->get(['id', 'parent_id', 'name'])
            ->keyBy('id');

        $paths = [];

        foreach ($groups as $group) {
            $names = [];
            $seen = [];
            $current = $group;

            while ($current && !isset($seen[$current->id])) {
                $seen[$current->id] = true;
                array_unshift($names, (string) $current->name);

                $current = $current->parent_id
                    ? $groups->get($current->parent_id)
                    : null;
            }

            $paths[$group->id] = implode(' → ', $names);
        }

        uasort($paths, 'strnatcasecmp');

        return array_map('intval', array_keys($paths));
    }

    /** Telefonni yagona ko'rinishga keltiradi: bo'shliq, qavs, tire olib tashlanadi. */
    private function normalizePhone(?string $phone): string
    {
        return preg_replace('/[^0-9+]/', '', (string) $phone) ?? '';
    }

    private function splitPhones(string $text): array
    {
        $parts = preg_split('/[;:]/', $text) ?: [];

        return array_values(array_unique(array_filter(
            array_map(fn($p) => $this->normalizePhone($p), $parts)
        )));
    }

    private function normalizeRequestPhones(Request $request): void
    {
        $phones = $request->input('phones');

        if (!is_array($phones)) {
            return;
        }

        foreach ($phones as $i => $p) {
            if (is_array($p) && isset($p['phone'])) {
                $phones[$i]['phone'] = $this->normalizePhone((string) $p['phone']);
            }
        }

        $request->merge(['phones' => $phones]);
    }


    private function phoneRules(?Subscriber $subscriber = null): array
    {
        $unique = Rule::unique('subscriber_phones', 'phone');

        if ($subscriber) {
            // Abonentning o'z raqamlari "band" hisoblanmaydi
            $unique->ignore($subscriber->id, 'subscriber_id');
        }

        return ['required', 'string', 'max:30', 'distinct', $unique];
    }

    private function phoneMessages(): array
    {
        return [
            'phones.*.phone.unique' => 'Bu telefon raqami bazada allaqachon bor: :input',
            'phones.*.phone.distinct' => 'Bir xil telefon raqami ikki marta kiritilgan: :input',
        ];
    }

    private function syncPhones(Subscriber $subscriber, array $phones): void
    {
        $keep = [];

        foreach ($phones as $i => $p) {
            $model = $subscriber->phones()->updateOrCreate(
                ['phone' => $p['phone']],
                [
                    'label' => $p['label'] ?? ($i === 0 ? 'Asosiy' : 'Qo‘shimcha'),
                    'is_primary' => $p['is_primary'] ?? ($i === 0),
                    'enabled' => $p['enabled'] ?? true,
                ]
            );

            $keep[] = $model->id;
        }

        $subscriber->phones()->whereNotIn('id', $keep)->delete();
    }

    public function store(Request $request)
    {
        $this->normalizeRequestPhones($request);

        $validated = $request->validate([
            'subscriber_group_id' => ['nullable', 'exists:subscriber_groups,id'],
            'name' => ['required', 'string', 'max:255'],
            'enabled' => ['sometimes', 'boolean'],
            'phones' => ['required', 'array', 'min:1', 'max:2'],
            'phones.*.phone' => $this->phoneRules(),
            'phones.*.label' => ['nullable', 'string', 'max:50'],
            'phones.*.is_primary' => ['boolean'],
            'phones.*.enabled' => ['boolean'],
        ], $this->phoneMessages());

        $subscriber = DB::transaction(function () use ($validated) {
            $subscriber = Subscriber::create([
                'subscriber_group_id' => $validated['subscriber_group_id'] ?? null,
                'name' => $validated['name'],
                'enabled' => $validated['enabled'] ?? true,
            ]);

            $this->syncPhones($subscriber, $validated['phones']);

            return $subscriber;
        });

        $subscriber->load(['group.parent', 'phones']);

        return response()->json([
            'success' => true,
            'message' => 'Abonent yaratildi.',
            'data' => $subscriber,
        ], 201);
    }

    public function show(Subscriber $subscriber)
    {
        $subscriber->load([
            'group.parent',
            'phones',
        ]);

        return response()->json([
            'success' => true,
            'data' => $subscriber,
        ]);
    }

    public function update(Request $request, Subscriber $subscriber)
    {
        $this->normalizeRequestPhones($request);

        $validated = $request->validate([
            'subscriber_group_id' => ['nullable', 'exists:subscriber_groups,id'],
            'name' => ['required', 'string', 'max:255'],
            'enabled' => ['sometimes', 'boolean'],
            'phones' => ['required', 'array', 'min:1', 'max:2'],
            'phones.*.phone' => $this->phoneRules($subscriber),
            'phones.*.label' => ['nullable', 'string', 'max:50'],
            'phones.*.is_primary' => ['boolean'],
            'phones.*.enabled' => ['boolean'],
        ], $this->phoneMessages());

        DB::transaction(function () use ($validated, $subscriber) {
            $subscriber->update([
                'subscriber_group_id' => $validated['subscriber_group_id'] ?? null,
                'name' => $validated['name'],
                'enabled' => $validated['enabled'] ?? true,
            ]);

            $this->syncPhones($subscriber, $validated['phones']);
        });

        $subscriber->load(['group.parent', 'phones']);

        return response()->json([
            'success' => true,
            'message' => 'Abonent yangilandi.',
            'data' => $subscriber,
        ]);
    }

    public function destroy(Subscriber $subscriber)
    {
        $subscriber->delete();

        return response()->json([
            'success' => true,
            'message' => 'Abonent o‘chirildi.',
        ]);
    }


    /**
     * Excel import. Vue fayl katta bo'lsa uni 200 tadan bo'lib yuboradi,
     * shuning uchun bir so'rovda ko'pi bilan 500 qator qabul qilinadi.
     *
     * Tezlik uchun: fayldagi hamma raqamlarning bazada bor-yo'qligi bitta so'rovda
     * tekshiriladi, kategoriyalar bir marta topiladi/yaratiladi (har qator uchun emas).
     */
    public function import(Request $request)
    {
        $validated = $request->validate([
            'subscribers' => ['required', 'array', 'min:1', 'max:500'],
            'subscribers.*.name' => ['required', 'string', 'max:255'],
            'subscribers.*.phone' => ['required', 'string', 'max:100'],
            'subscribers.*.category' => ['required', 'string', 'max:255'],
        ]);

        $rows = $validated['subscribers'];

        // Fayldagi hamma raqamlar: bazada borlari bitta so'rov bilan olinadi.
        // Kalit "p" bilan boshlanadi: PHP "998..." kabi raqamli kalitlarni songa aylantirib yubormasligi uchun.
        $wanted = [];

        foreach ($rows as $row) {
            foreach ($this->splitPhones($row['phone']) as $phone) {
                $wanted[] = (string) $phone;
            }
        }

        $takenBy = [];

        foreach (array_chunk(array_unique($wanted), 1000) as $chunk) {
            SubscriberPhone::query()
                ->whereIn('phone', $chunk)
                ->with('subscriber:id,name')
                ->get()
                ->each(function ($phone) use (&$takenBy) {
                    $takenBy['p' . $phone->phone] = (string) $phone->subscriber?->name;
                });
        }

        $added = 0;
        $skipped = 0;
        $errors = [];
        $groupIds = [];

        foreach ($rows as $index => $row) {
            $rowNumber = $index + 2; // Excel'da 1-qator sarlavha

            try {
                $phones = $this->splitPhones($row['phone']);

                if (count($phones) < 1) {
                    throw new \Exception('Telefon raqami mavjud emas.');
                }

                if (count($phones) > 2) {
                    throw new \Exception('Abonentda maksimal 2 ta telefon bo‘lishi mumkin (; bilan ajrating).');
                }

                foreach ($phones as $phone) {
                    if (!preg_match('/^\+?[0-9]{3,15}$/', $phone)) {
                        throw new \Exception("Telefon raqami noto‘g‘ri: {$phone}");
                    }
                }

                // Raqam bazada (yoki shu faylning oldingi qatorida) bo'lsa, qator o'tkazib yuboriladi
                foreach ($phones as $phone) {
                    $key = 'p' . $phone;

                    if (isset($takenBy[$key])) {
                        throw new \RuntimeException(
                            "Raqam bazada bor: {$phone} ({$takenBy[$key]})"
                        );
                    }
                }

                // Kategoriya: tekshiruvlardan keyin, tranzaksiyadan TASHQARIDA topiladi/yaratiladi
                // (qator xato bo'lsa ham kategoriya ID si keshda yaroqli qoladi)
                $categoryName = trim($row['category']);
                $groupKey = mb_strtolower($categoryName);

                if (!isset($groupIds[$groupKey])) {
                    $groupIds[$groupKey] = SubscriberGroup::firstOrCreate(
                        ['parent_id' => null, 'name' => $categoryName],
                        ['enabled' => true]
                    )->id;
                }

                $groupId = $groupIds[$groupKey];
                $name = trim($row['name']);

                DB::transaction(function () use ($groupId, $name, $phones) {
                    $subscriber = Subscriber::create([
                        'subscriber_group_id' => $groupId,
                        'name' => $name,
                        'enabled' => true,
                    ]);

                    $subscriber->phones()->createMany(
                        array_map(fn ($phone, $i) => [
                            'phone' => $phone,
                            'label' => $i === 0 ? 'Asosiy' : 'Qo‘shimcha',
                            'is_primary' => $i === 0,
                            'enabled' => true,
                        ], $phones, array_keys($phones))
                    );
                });

                foreach ($phones as $phone) {
                    $takenBy['p' . $phone] = $name;
                }

                $added++;
            } catch (\RuntimeException $e) {
                $skipped++;
                $errors[] = ['row' => $rowNumber, 'message' => $e->getMessage()];
            } catch (\Throwable $e) {
                $errors[] = ['row' => $rowNumber, 'message' => $e->getMessage()];
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Excel import yakunlandi.',
            'data' => [
                'added' => $added,
                'updated' => 0,
                'skipped' => $skipped,
                'errors' => $errors,
                'total' => count($rows),
            ],
        ]);
    }
}
