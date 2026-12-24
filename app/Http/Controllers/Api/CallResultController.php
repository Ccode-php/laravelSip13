<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\CampaignRecipient;
use App\Support\RecipientGroups;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class CallResultController extends Controller
{
    /**
     * Barcha kampaniyalar bo‘yicha qo‘ng‘iroq natijalari (ABONENT bo‘yicha, sahifalangan).
     *
     * Filtrlar: campaign_id, status (answered | not_answered | active), search (ism, telefon, kategoriya)
     */
    public function index(Request $request)
    {
        $request->validate([
            'campaign_id' => ['nullable', 'integer'],
            'status' => ['nullable', Rule::in(RecipientGroups::FILTERS)],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:1000'],
        ]);

        $query = CampaignRecipient::query();

        if ($request->filled('campaign_id')) {
            $query->where('campaign_id', (int) $request->input('campaign_id'));
        }

        // Qidiruv: abonentning istalgan raqami mos kelsa, abonent topiladi
        if ($request->filled('search')) {
            $search = trim($request->input('search'));

            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('group_name', 'like', "%{$search}%");
            });
        }

        return response()->json(
            RecipientGroups::paginate(
                $query,
                $request->input('status'),
                newestFirst: true,
                perPage: (int) $request->input('per_page', 50)
            )
        );
    }
}
