<?php

namespace App\Http\Controllers\Contaduria;

use App\Http\Controllers\Controller;
use App\Http\Requests\Contaduria\UpdateDteCounterRequest;
use App\Services\Contaduria\DteCounterForm;
use App\Services\Dte\DteCounterService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

class DteCounterController extends Controller
{
    public function index(DteCounterService $counters): View
    {
        return view('contaduria.contadores', ['counters' => $counters->all(), 'environment' => config('services.factec.environment')]);
    }

    public function update(UpdateDteCounterRequest $request, string $type, DteCounterService $counters): RedirectResponse
    {
        $data = $request->validated();
        DteCounterForm::apply($counters, $request->user(), $type, $data);

        return to_route('contaduria.contadores.index')->with('status', 'Contador actualizado. El siguiente correlativo será '.str_pad((string) $data['next'], 15, '0', STR_PAD_LEFT).'.');
    }
}
