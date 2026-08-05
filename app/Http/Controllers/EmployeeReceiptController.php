<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\AgentToolLog;
use App\Models\AiEmployee;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class EmployeeReceiptController extends Controller
{
    /**
     * Render the per-tool-call receipt page. Linked from the agent's
     * "Sources" footer in Slack — lets the user verify exactly what the
     * agent asked an integration and what came back.
     */
    public function show(AiEmployee $employee, AgentToolLog $receipt): Response
    {
        $this->authorize('view', $employee);
        abort_unless($receipt->ai_employee_id === $employee->id, 404);

        return Inertia::render('Employees/Receipt', [
            'employee' => [
                'id' => $employee->id,
                'name' => $employee->name,
            ],
            'receipt' => [
                'id' => $receipt->receipt_id,
                'tool' => $receipt->tool_name,
                'action' => $receipt->action_name,
                'method' => $receipt->method,
                'target_url' => $receipt->target_url,
                'status_code' => $receipt->status_code,
                'duration_ms' => $receipt->duration_ms,
                'response_size' => $receipt->response_size,
                'created_at' => $receipt->created_at?->toIso8601String(),
                'created_at_human' => $receipt->created_at?->diffForHumans(),
                'request_params' => $receipt->request_params,
                'response_body' => $receipt->response_body,
                'error_message' => $receipt->error_message,
            ],
        ]);
    }

    /**
     * Short alias `/r/{receipt}` used in Slack footers. Resolves to the
     * canonical employee-scoped URL once we know who owns the log.
     */
    public function shortRedirect(Request $request, AgentToolLog $receipt): RedirectResponse
    {
        abort_unless($receipt->user_id === $request->user()?->id, 404);

        return redirect()->route('employees.receipts.show', [
            'employee' => $receipt->ai_employee_id,
            'receipt' => $receipt->receipt_id,
        ]);
    }
}
