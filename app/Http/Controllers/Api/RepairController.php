<?php

namespace App\Http\Controllers\Api;

use App\Domain\Operations\RepairService;
use App\Http\Controllers\Controller;
use App\Support\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Repair tickets (job cards) for the repair counter. Everything needs Manage repair tickets in
 * the ticket's branch and the `repairs` module. Charges are collected at delivery through a
 * normal POS sale that names the ticket (`repair_ticket` on POST operations/sales).
 */
class RepairController extends Controller
{
    private const MONEY = ['string', 'regex:/^\d{1,10}(?:\.\d{1,2})?$/'];

    private const PHONE = ['string', 'max:30', 'regex:/^\+?[0-9][0-9\s\-()]{5,29}$/'];

    public function __construct(private RepairService $repairs) {}

    private static function fields(bool $creating): array
    {
        $required = $creating ? 'required' : 'sometimes|required';

        return [
            'customer_name' => [$creating ? 'required_without:customer' : 'sometimes', 'nullable', 'string', 'max:120'],
            'customer_phone' => [$creating ? 'required_without:customer' : 'sometimes', 'nullable', ...self::PHONE],
            'device_type' => "$required|string|max:40", 'brand' => "$required|string|max:60", 'model' => "$required|string|max:80",
            'serial' => 'sometimes|nullable|string|max:60', 'accessories' => 'sometimes|nullable|string|max:255', 'condition_note' => 'sometimes|nullable|string|max:500',
            'problem' => "$required|string|min:3|max:1000", 'estimate' => ['sometimes', 'nullable', ...self::MONEY],
            'promised_at' => 'sometimes|nullable|date_format:Y-m-d', 'assigned_to' => 'sometimes|nullable|uuid',
        ];
    }

    private static function messages(): array
    {
        return [
            'customer_phone.required_without' => "Enter the customer's phone number.",
            'customer_name.required_without' => "Enter the customer's name.",
            'customer_phone.regex' => 'Enter a valid phone number.',
            'problem.min' => 'Describe the problem in at least 3 characters.',
        ];
    }

    public function index(Request $r, TenantContext $c)
    {
        $d = $r->validate(['branch' => 'required|uuid', 'status' => ['sometimes', 'nullable', Rule::in(['open', 'all', ...RepairService::STATUSES])], 'q' => 'nullable|string|max:60', 'page' => 'sometimes|integer|min:1']);

        return $this->repairs->index($c, $d);
    }

    public function store(Request $r, TenantContext $c)
    {
        $d = $r->validate(['idempotency_key' => 'required|uuid', 'branch' => 'required|uuid', 'customer' => 'nullable|uuid'] + self::fields(true), self::messages());
        [$ticket, $replayed] = $this->repairs->create($c, $d);
        $document = $this->repairs->document($c, $ticket);

        return $replayed ? response()->json($document + ['replayed' => true]) : response()->json($document, 201);
    }

    public function show(string $repair, TenantContext $c)
    {
        return $this->repairs->document($c, $this->repairs->find($c, $repair));
    }

    public function update(Request $r, string $repair, TenantContext $c)
    {
        $d = $r->validate(['version' => 'required|integer|min:1'] + self::fields(false), self::messages());

        return $this->repairs->document($c, $this->repairs->update($c, $repair, $d));
    }

    public function status(Request $r, string $repair, TenantContext $c)
    {
        $d = $r->validate(['status' => ['required', Rule::in(RepairService::STATUSES)], 'note' => 'nullable|string|max:1000']);

        return $this->repairs->document($c, $this->repairs->changeStatus($c, $repair, $d['status'], $d['note'] ?? null));
    }

    public function note(Request $r, string $repair, TenantContext $c)
    {
        $d = $r->validate(['note' => 'required|string|min:1|max:1000']);

        return $this->repairs->document($c, $this->repairs->addNote($c, $repair, $d['note']));
    }

    public function deposit(Request $r, string $repair, TenantContext $c)
    {
        $d = $r->validate(['idempotency_key' => 'required|uuid', 'shift' => 'nullable|uuid', 'amount' => ['required', ...self::MONEY],
            'method' => ['required', Rule::in(RepairService::DEPOSIT_METHODS)], 'reference' => 'nullable|string|max:120']);

        return response()->json($this->repairs->document($c, $this->repairs->deposit($c, $repair, $d)), 201);
    }

    public function warrantyCheck(Request $r, TenantContext $c)
    {
        $d = $r->validate(['serial' => 'required|string|min:3|max:60']);

        return $this->repairs->warrantyCheck($c, $d['serial']);
    }
}
