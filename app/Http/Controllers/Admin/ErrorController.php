<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminLog;
use App\Models\AppError;
use App\Platform\ErrorLog;
use App\Platform\FailedJobs;
use Illuminate\Http\Request;

/** Errors of the app itself and background jobs that gave up, so nobody has to read log files. */
class ErrorController extends Controller
{
    public function index(Request $request)
    {
        $solved = ($request->validate(['show' => 'nullable|in:open,solved'])['show'] ?? 'open') === 'solved';

        return ['open' => AppError::whereNull('solved_at')->count(), 'page' => AppError::with('tenant:id,name')->whereNull('solved_at', not: $solved)->latest('last_at')->latest('id')->simplePaginate(30)];
    }

    /** One of them, or all that are open. It opens again by itself when it happens again. */
    public function solve(?AppError $error = null)
    {
        $n = AppError::whereNull('solved_at')->when($error?->exists, fn ($q) => $q->whereKey($error->id))->update(['solved_at' => now()]);
        AdminLog::record('errors.solved', $error?->exists ? $error->type : "{$n} errors");

        return response()->noContent();
    }

    public function jobs(FailedJobs $jobs)
    {
        return $jobs->page();
    }

    public function again(FailedJobs $jobs, ?int $id = null)
    {
        AdminLog::record('jobs.again', ($n = $jobs->again($id)).' jobs');

        return ['again' => $n];
    }

    public function remove(FailedJobs $jobs, ?int $id = null)
    {
        AdminLog::record('jobs.removed', $jobs->remove($id).' jobs');

        return response()->noContent();
    }

    /** Sent by the browser when a page crashed. Used by both apps. */
    public function browser(Request $request)
    {
        $data = $request->validate(['message' => 'required|string|max:500', 'page' => 'required|string|max:250']);
        ErrorLog::browser($data['message'], $data['page']);

        return response()->noContent();
    }
}
