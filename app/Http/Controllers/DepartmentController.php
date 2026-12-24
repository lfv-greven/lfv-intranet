<?php

namespace App\Http\Controllers;

use App\External\Gotenberg;
use App\Models\Department;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

class DepartmentController extends Controller
{
    public function teamDescriptions(Gotenberg $gotenberg)
    {
        $pdf = Cache::remember('pdf:team-descriptions:v9', 60 * 60, function () use ($gotenberg) {
            $departments = Department::orderBy('name')->lazy();

            return $gotenberg->htmlToPdf(
                view('pdf.department-descriptions', compact('departments'))->render(),
                ['logo.svg' => File::get(resource_path('images/logo/logo.svg'))],
            );
        });

        return response()->pdf($pdf, 'Teams.pdf');
    }
}
