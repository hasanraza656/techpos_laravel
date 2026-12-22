<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\Audit;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The business's own subscription invoices (billing_invoices issued by the platform). Read only and
 * scoped to the current tenant; another business's invoice is a 404. Billing invoices have no
 * draft state: they are issued, paid or void, and all three stay in the history (a voided invoice
 * is kept and marked void, as the platform keeps it). The platform's internal void reason is not shown.
 */
final class BillingInvoiceController extends Controller
{
    private const NOTE = 'Subscription billing document. An unpaid invoice does not activate paid features.';

    private function assertCanView(TenantContext $c): void
    {
        // Same permission as the Subscription page's payment history (PaymentController::index).
        abort_unless($c->allows('subscriptions.view') || $c->allows('subscriptions.manage'), 403, 'You do not have permission for this action.');
    }

    public function index(Request $r, TenantContext $c)
    {
        $this->assertCanView($c);
        $d = $r->validate(['status' => 'nullable|in:issued,paid,void,overdue', 'per_page' => 'nullable|integer|min:1|max:50']);
        $today = now()->toDateString();
        $q = DB::table('billing_invoices as b')->join('plans as p', 'p.id', '=', 'b.plan_id')->leftJoin('subscription_payments as sp', 'sp.id', '=', 'b.payment_id')->where('b.tenant_id', $c->tenant->id);
        if (($d['status'] ?? null) === 'overdue') {
            $q->where('b.status', 'issued')->where('b.due_on', '<', $today)->where(fn ($w) => $w->whereNull('sp.status')->orWhere('sp.status', '!=', 'pending_review'));
        } elseif (! empty($d['status'])) {
            $q->where('b.status', $d['status']);
        }

        return $q->select('b.public_id', 'b.number', 'b.status', 'b.currency', 'b.amount', 'b.issued_on', 'b.due_on', 'b.paid_at', 'b.period_start', 'b.period_end', 'b.voided_at', 'p.name as plan_name', 'sp.public_id as payment', 'sp.status as payment_status')
            ->orderByDesc('b.issued_on')->orderByDesc('b.id')->paginate($d['per_page'] ?? 20)
            ->through(function ($row) use ($today) {
                $row->amount = bcadd((string) $row->amount, '0', 2);
                // Same rule as the platform: a proof awaiting review is not overdue.
                $row->overdue = $row->status === 'issued' && (string) $row->due_on < $today && $row->payment_status !== 'pending_review';

                return $row;
            });
    }

    public function document(Request $r, string $invoice, TenantContext $c)
    {
        $this->assertCanView($c);
        $b = DB::table('billing_invoices')->where('tenant_id', $c->tenant->id)->where('public_id', $invoice)->first();
        abort_unless($b, 404, 'Invoice not found.');
        Audit::record('billing.invoice_document_viewed', $c->tenant->id, $b->public_id);
        $total = bcadd((string) $b->amount, '0', 2);
        $seller = json_decode($b->seller, true) ?: [];
        $client = json_decode($b->client, true) ?: [];
        $lines = json_decode($b->lines, true) ?: [];

        if ($r->query('format') === 'json') {
            return ['public_id' => $b->public_id, 'number' => $b->number, 'status' => $b->status, 'currency' => $b->currency,
                'issued_on' => $b->issued_on, 'due_on' => $b->due_on, 'paid_at' => $b->paid_at, 'voided_at' => $b->voided_at, 'period_start' => $b->period_start, 'period_end' => $b->period_end,
                'plan_name' => DB::table('plans')->where('id', $b->plan_id)->value('name'),
                'seller' => $seller, 'bill_to' => $client, 'lines' => $lines, 'totals' => ['subtotal' => $total, 'total' => $total], 'note' => self::NOTE];
        }

        // The platform's printable renderer, fed from the same immutable invoice snapshot.
        return response()->view('platform.document', ['title' => 'Subscription invoice', 'number' => $b->number, 'currency' => $b->currency, 'total' => $total, 'status' => $b->status,
            'issued' => $b->issued_on, 'due' => $b->due_on, 'seller' => $seller, 'client' => $client, 'lines' => $lines, 'note' => self::NOTE])
            ->header('Cache-Control', 'private, no-store')->header('X-Content-Type-Options', 'nosniff');
    }
}
