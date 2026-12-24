<?php

namespace App\Http\Controllers;

use App\Models\Integration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class UnsubscribeController
{
    public function __invoke(Request $request, int $destination)
    {
        abort_if(config('laraowl.managed_mail'), 404);

        return DB::transaction(function () use ($request, $destination) {
            $target = Integration::where('type', 'email')->lockForUpdate()->findOrFail($destination);
            $email = $target->data['email'] ?? '';
            abort_unless($email && hash_equals(hash('sha256', strtolower(trim($email))), (string) $request->query('recipient')), 403);
            if ($done = $request->isMethod('post')) {
                $target->update(['is_enabled' => false]);
            }

            return response()->view('emails.unsubscribe', compact('done'))->header('Cache-Control', 'no-store');
        });
    }
}
