<?php

namespace App\Http\Controllers;

abstract class Controller
{
    /** Replace with your own auth ($request->user()). The example has one signed-in customer. */
    protected function currentCustomer(): array
    {
        return ['id' => 'cust_demo', 'name' => 'Acme Studio'];
    }
}
