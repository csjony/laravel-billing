<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CustomerResource;
use App\Http\Resources\InvoiceResource;
use App\Models\Customer;
use Illuminate\Http\Request;

class CustomerController extends Controller
{
    public function index()
    {
        return CustomerResource::collection(
            Customer::with('subscriptions.plan', 'subscriptions.pendingPlan')->orderBy('id')->paginate(50)
        );
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'email' => ['required', 'email', 'max:254', 'unique:customers,email'],
        ]);

        return (new CustomerResource(Customer::create($data)))->response()->setStatusCode(201);
    }

    public function show(Customer $customer)
    {
        return new CustomerResource($customer->load('subscriptions.plan', 'subscriptions.pendingPlan'));
    }

    public function invoices(Customer $customer)
    {
        return InvoiceResource::collection($customer->invoices()->with('lines')->latest('id')->paginate(20));
    }
}
