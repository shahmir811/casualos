<?php

namespace App\Http\Controllers;

use App\Models\BankAccount;
use App\Models\Customer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CustomerController extends Controller
{
    public function index(Request $request)
    {
        $search = $request->query('search');
        // 'active' (default) uses Customer's normal query — soft-deleted
        // rows are already excluded by the model's global scope. 'deleted'
        // flips to onlyTrashed() so admin has somewhere to actually find
        // and restore an account a customer deleted by accident.
        $status = $request->query('status', 'active') === 'deleted' ? 'deleted' : 'active';

        $customers = Customer::withCount('orders')
            ->when($status === 'deleted', fn($q) => $q->onlyTrashed())
            ->when($search, fn($q) => $q->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                  ->orWhere('email', 'like', "%{$search}%")
                  ->orWhere('contact_number', 'like', "%{$search}%");
            }))
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        $hideFinancials = Auth::user()->role === 'production_manager';

        return view('customers.index', compact('customers', 'hideFinancials', 'status'));
    }

    public function create()
    {
        return view('customers.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'           => 'required|string|max:255',
            'contact_number' => 'required|string|max:30',
            'city'           => 'required|string|max:100',
            'country'        => 'required|string|in:' . implode(',', Customer::COUNTRIES),
            'address'        => 'nullable|string|max:255',
            'email'          => 'required|email|unique:customers,email',
        ]);

        $validated['created_by'] = auth()->id();

        $customer = Customer::create($validated);

        activity()
            ->performedOn($customer)
            ->causedBy(Auth::user())
            ->event('detail')
            ->withProperties([
                'name'           => $customer->name,
                'email'          => $customer->email,
                'contact_number' => $customer->contact_number,
                'city'           => $customer->city,
                'country'        => $customer->country,
                'address'        => $customer->address,
            ])
            ->log('Customer "' . $customer->name . '" created');

        return redirect()->route('customers.show', $customer)
            ->with('success', 'Customer "' . $customer->name . '" added.');
    }

    public function show(Customer $customer)
    {
        $customer->load([
            'orders' => fn($q) => $q->latest(),
            'orders.catalogue',
            'advancePayments.bankAccount',
            'refunds.refundedBy',
            'refunds.order',
            'refunds.reduction',
        ])->loadCount('orders');
        $bankAccounts = BankAccount::where('is_active', true)->orderBy('title')->get();
        $hideFinancials = Auth::user()->role === 'production_manager';
        $isAdmin = Auth::user()->role === 'admin';

        return view('customers.show', compact('customer', 'bankAccounts', 'hideFinancials', 'isAdmin'));
    }

    public function edit(Customer $customer)
    {
        return view('customers.edit', compact('customer'));
    }

    public function update(Request $request, Customer $customer)
    {
        $validated = $request->validate([
            'name'           => 'required|string|max:255',
            'contact_number' => 'required|string|max:30',
            'city'           => 'required|string|max:100',
            'country'        => 'required|string|in:' . implode(',', Customer::COUNTRIES),
            'address'        => 'nullable|string|max:255',
            'email'          => 'required|email|unique:customers,email,' . $customer->id,
        ]);

        $logProps = ['customer' => $validated['name']];
        foreach (['name', 'email', 'contact_number', 'city', 'country', 'address'] as $field) {
            $old = (string) ($customer->getOriginal($field) ?? '');
            $new = (string) ($validated[$field] ?? '');
            if ($old !== $new) {
                $logProps[$field] = $old . ' → ' . $new;
            }
        }

        $customer->update($validated);

        activity()
            ->performedOn($customer)
            ->causedBy(Auth::user())
            ->event('detail')
            ->withProperties($logProps)
            ->log('Customer "' . $customer->name . '" profile updated');

        return redirect()->route('customers.show', $customer)
            ->with('success', 'Customer updated.');
    }

    /**
     * Undoes the app's self-serve account deletion (DELETE /api/me) —
     * admin-only. Clears deleted_at; portal_token stays rotated (set on
     * delete, see Api\AuthController::destroy()) since the old WhatsApp
     * link is gone for good, so the admin must send the customer a fresh
     * one after restoring.
     */
    public function restore(Customer $customer)
    {
        $customer->restore();

        activity()
            ->performedOn($customer)
            ->causedBy(Auth::user())
            ->event('detail')
            ->log('Customer "' . $customer->name . '" account restored');

        return redirect()->route('customers.show', $customer)
            ->with('success', 'Customer restored. Send them a fresh portal link — their old one no longer works.');
    }
}
