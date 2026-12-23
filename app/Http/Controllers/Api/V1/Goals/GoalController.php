<?php

namespace App\Http\Controllers\Api\V1\Goals;

use App\Http\Controllers\Controller;
use App\Models\Goals\PersonalGoal;
use App\Services\Goals\GoalProgressService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class GoalController extends Controller
{
    public function __construct(
        private readonly GoalProgressService $progress,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json($this->progress->forUser($request->user()));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'metric' => ['required', 'string', Rule::in(PersonalGoal::METRICS)],
            'period' => ['required', 'string', Rule::in(['month', 'year'])],
            'target' => ['required', 'integer', 'min:1', 'max:100000'],
            'year' => ['required', 'integer', 'min:2020', 'max:2100'],
            'month' => ['nullable', 'integer', 'min:1', 'max:12'],
        ]);

        if ($data['period'] === 'month' && empty($data['month'])) {
            $data['month'] = now()->month;
        }

        $goal = PersonalGoal::query()->create([
            ...$data,
            'user_id' => $request->user()->id,
            'month' => $data['period'] === 'year' ? null : $data['month'],
            'is_active' => true,
        ]);

        return response()->json($this->progress->formatGoal($request->user(), $goal), 201);
    }

    public function update(Request $request, PersonalGoal $goal): JsonResponse
    {
        if ($goal->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $data = $request->validate([
            'title' => ['sometimes', 'string', 'max:160'],
            'target' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        $goal->update($data);

        return response()->json($this->progress->formatGoal($request->user(), $goal->fresh()));
    }

    public function destroy(Request $request, PersonalGoal $goal): JsonResponse
    {
        if ($goal->user_id !== $request->user()->id) {
            return response()->json(['message' => 'Not found.'], 404);
        }

        $goal->delete();

        return response()->json(['message' => 'Goal deleted.']);
    }
}
