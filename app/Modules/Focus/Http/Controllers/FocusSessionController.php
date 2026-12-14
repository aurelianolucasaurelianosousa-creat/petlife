<?php

namespace App\Modules\Focus\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\FocusSession;
use App\Models\User;
use App\Modules\Focus\Actions\CancelFocusSession;
use App\Modules\Focus\Actions\CompleteFocusSession;
use App\Modules\Focus\Actions\StartFocusSession;
use App\Modules\Focus\Enums\FocusSessionCategory;
use App\Modules\Focus\Enums\FocusSessionDuration;
use App\Modules\Focus\Http\Requests\StartFocusSessionRequest;
use App\Modules\Focus\Http\Resources\FocusSessionResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\Gate;

class FocusSessionController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        Gate::authorize('viewAny', FocusSession::class);

        return FocusSessionResource::collection(
            $user->focusSessions()
                ->with('task:id,title')
                ->latest('started_at')
                ->paginate(15),
        );
    }

    public function store(
        StartFocusSessionRequest $request,
        StartFocusSession $startFocusSession,
    ): JsonResponse {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        Gate::authorize('create', FocusSession::class);

        $data = $request->validated();
        $focusSession = $startFocusSession->execute(
            $user,
            FocusSessionCategory::from($data['category']),
            FocusSessionDuration::from((int) $data['duration_minutes']),
            isset($data['task_id']) ? (int) $data['task_id'] : null,
        );

        return (new FocusSessionResource($focusSession->load('task:id,title')))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, string $focusSession): FocusSessionResource
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $focusSession = $user->focusSessions()
            ->with('task:id,title')
            ->findOrFail($focusSession);
        Gate::authorize('view', $focusSession);

        return new FocusSessionResource($focusSession);
    }

    public function complete(
        Request $request,
        string $focusSession,
        CompleteFocusSession $completeFocusSession,
    ): FocusSessionResource {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $ownedFocusSession = $user->focusSessions()->findOrFail($focusSession);
        Gate::authorize('update', $ownedFocusSession);

        $focusSession = $completeFocusSession->execute($user, $focusSession);

        return new FocusSessionResource($focusSession->load('task:id,title'));
    }

    public function cancel(
        Request $request,
        string $focusSession,
        CancelFocusSession $cancelFocusSession,
    ): FocusSessionResource {
        $user = $request->user();
        abort_unless($user instanceof User, 403);
        $ownedFocusSession = $user->focusSessions()->findOrFail($focusSession);
        Gate::authorize('update', $ownedFocusSession);

        $focusSession = $cancelFocusSession->execute($user, $focusSession);

        return new FocusSessionResource($focusSession->load('task:id,title'));
    }
}
