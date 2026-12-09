<?php

namespace App\Modules\Gym\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Payroll\Models\Employee;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** «دوامي» (2026-12-09): an employee's own shifts and requests — any account linked to an employee file, no permission. */
class MyShiftsController extends Controller
{
    public function index(Request $request): Response
    {
        $employee = $this->me($request);

        return Inertia::render('Gym/Shifts/Mine', ['employee' => ['id' => $employee->id, 'name' => $employee->name]]);
    }

    /** The signed-in account's own employee file; none: 404 (the page and its requests are hers alone). */
    protected function me(Request $request): Employee
    {
        return Employee::where('user_id', $request->user()->id)->firstOrFail();
    }
}
