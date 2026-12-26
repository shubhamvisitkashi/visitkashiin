<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin\Admin;
use App\Models\PaymentAccount;
use App\Services\PaymentTransactionQuery;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class PaymentTransactionController extends Controller
{
    public const PER_PAGE = [25, 50, 100, 200];

    public const PRESETS = [
        'today' => 'Today', 'yesterday' => 'Yesterday', '7d' => '7 days', 'month' => 'This month',
        'last_month' => 'Last month', 'fy' => 'This FY', 'all' => 'All time', 'custom' => 'Custom',
    ];

    public function __construct()
    {
        $this->middleware('permission:payment-view');
    }

    public function index(Request $request, PaymentTransactionQuery $transactions)
    {
        $user    = auth('admin')->user();
        $seesAll = $user->hasAnyRole(['Super Admin', 'Admin', 'Manager']);
        $seeDeleted = $seesAll && $user->can('payment-delete');

        [$filters, $problems] = $this->filters($request, $seeDeleted);

        $ownerId = $seesAll ? null : (int) $user->id;
        $query   = $transactions->filtered($filters, $ownerId);
        $totals = $transactions->totals($query);
        $rows   = $transactions->paginate($query, $filters)
            ->appends($request->except('page'));

        return view('admin.payment-transactions.index', [
            'page_title' => 'Payment Transactions',
            'rows'       => $rows,
            'totals'     => $totals,
            'f'          => $filters,
            'problems'   => $problems,
            'seesAll'    => $seesAll,
            'seeDeleted' => $seeDeleted,
            'properties' => $transactions->properties($ownerId),
            'accounts'   => PaymentAccount::orderBy('account_name')->get(['id', 'account_name', 'is_active']),
            'staff'      => $seesAll ? Admin::orderBy('name')->get(['id', 'name']) : collect(),
        ]);
    }

    /**
     * Read the query string. A bad value is dropped and reported rather than
     * redirecting, which would loop on a bookmarked GET URL.
     *
     * @return array{0: array, 1: string[]}
     */
    private function filters(Request $request, bool $seeDeleted): array
    {
        $rules = [
            'preset'         => [Rule::in(array_keys(self::PRESETS))],
            'from'           => ['date_format:Y-m-d'],
            'to'             => ['date_format:Y-m-d'],
            'q'              => ['string', 'max:100'],
            'property'       => ['string', 'max:255'],
            'direction'      => [Rule::in(['in', 'out'])],
            'source'         => ['array'],
            'source.*'       => [Rule::in(array_keys(PaymentTransactionQuery::SOURCES))],
            'method'         => ['array'],
            'method.*'       => [Rule::in(array_keys(PaymentTransactionQuery::METHODS))],
            'account_id'     => ['array'],
            'account_id.*'   => ['regex:/^(none|\d+)$/'],
            'received_by'    => ['integer'],
            'cash_receiver'  => ['string', 'max:100'],
            'min'            => ['numeric', 'min:0'],
            'max'            => ['numeric', 'min:0'],
            'booking_status' => [Rule::in(['pending', 'confirmed', 'assigned', 'in_progress', 'completed', 'cancelled'])],
            'has_reference'  => [Rule::in(['yes', 'no'])],
            'record'         => [Rule::in($seeDeleted ? ['active', 'deleted', 'all'] : ['active'])],
            'sort'           => [Rule::in(array_keys(PaymentTransactionQuery::SORTS))],
            'dir'            => [Rule::in(['asc', 'desc'])],
            'per_page'       => [Rule::in(self::PER_PAGE)],
        ];

        $input = array_filter($request->only(array_filter(array_keys($rules), fn ($k) => !str_contains($k, '.'))),
            fn ($v) => $v !== null && $v !== '' && $v !== []);

        $errors = Validator::make($input, $rules)->errors();
        $bad    = array_unique(array_map(fn ($k) => explode('.', $k)[0], $errors->keys()));
        $input  = array_diff_key($input, array_flip($bad));
        $problems = $errors->all();

        $preset = $input['preset'] ?? (isset($input['from']) || isset($input['to']) ? 'custom' : 'month');
        [$from, $to] = $this->range($preset, $input['from'] ?? null, $input['to'] ?? null);

        if ($from && $to && $from > $to) {
            $problems[] = '"To" date is before "From" date, so the two were swapped.';
            [$from, $to] = [$to, $from];
        }

        return [array_merge([
            'q' => '', 'property' => '', 'direction' => '', 'source' => [], 'method' => [], 'account_id' => [],
            'received_by' => '', 'cash_receiver' => '', 'min' => '', 'max' => '',
            'booking_status' => '', 'has_reference' => '', 'record' => 'active',
            'sort' => 'date', 'dir' => 'desc', 'per_page' => 25,
        ], $input, ['preset' => $preset, 'from' => $from, 'to' => $to]), $problems];
    }

    private function range(string $preset, ?string $from, ?string $to): array
    {
        $today = Carbon::today();
        $d     = fn (Carbon $c) => $c->toDateString();

        switch ($preset) {
            case 'today':
                return [$d($today), $d($today)];
            case 'yesterday':
                return [$d($today->copy()->subDay()), $d($today->copy()->subDay())];
            case '7d':
                return [$d($today->copy()->subDays(6)), $d($today)];
            case 'month':
                return [$d($today->copy()->startOfMonth()), $d($today->copy()->endOfMonth())];
            case 'last_month':
                $last = $today->copy()->subMonthNoOverflow();
                return [$d($last->copy()->startOfMonth()), $d($last->copy()->endOfMonth())];
            case 'fy': // Indian financial year, 1 April to 31 March
                $year = $today->month >= 4 ? $today->year : $today->year - 1;
                return ["{$year}-04-01", ($year + 1) . '-03-31'];
            case 'all':
                return [null, null];
            default:
                return [$from, $to];
        }
    }
}
