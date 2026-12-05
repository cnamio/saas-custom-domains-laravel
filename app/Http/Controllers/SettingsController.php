<?php

namespace App\Http\Controllers;

use App\Services\Cnamio;
use Illuminate\View\View;

class SettingsController extends Controller
{
    public function show(Cnamio $cnamio): View
    {
        return view('settings', ['customer' => $this->currentCustomer(), 'mode' => $cnamio->mode()]);
    }
}
