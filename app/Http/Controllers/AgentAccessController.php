<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreAgentAccessRequest;
use App\Mcp\Servers\LaboratoryServer;
use App\Mcp\Tools\WritingTool;
use App\Models\AgentRequest;
use App\Models\User;
use App\Services\SampleLaboratoryAccess;
use App\Support\Agents\AgentAccess;
use App\Support\Agents\RecordCatalogue;
use App\Support\Agents\StaffRoute;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Mcp\Server;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** Where a person gives an agent access to the laboratory, sees what it did and ends that access. */
final class AgentAccessController extends Controller
{
    public const LOG = 'agent_access';

    private const RECENT = 40;

    public function __construct(private readonly AgentAccess $access, private readonly SampleLaboratoryAccess $laboratory) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user->canAny([AgentAccess::USE, AgentAccess::MANAGE]), 403);
        $labId = $this->laboratory->activeLabId();
        $everyone = $user->can(AgentAccess::MANAGE);
        $asked = AgentRequest::query()->where('lab_id', $labId)->when(! $everyone, fn (Builder $query) => $query->where('user_id', $user->id));
        $filters = $request->validate(['show' => ['nullable', 'in:writes,refused']]);

        return Inertia::render('Agents/Index', [
            'address' => url(AgentAccess::PATH),
            'available' => class_exists(Server::class),
            'labId' => $labId,
            'can' => ['create' => $user->can(AgentAccess::USE) && ! $request->session()->has('impersonate'), 'everyone' => $everyone],
            'validity' => AgentAccess::VALIDITY_DAYS,
            'accesses' => fn (): array => $this->accesses($user, $labId, $everyone),
            'month' => fn (): array => [
                'requests' => (clone $asked)->where('created_at', '>=', now()->subDays(30))->count(),
                'recorded' => (clone $asked)->where('created_at', '>=', now()->subDays(30))->where('writes', true)->where('outcome', AgentRequest::DONE)->count(),
                'refused' => (clone $asked)->where('created_at', '>=', now()->subDays(30))->whereIn('outcome', [AgentRequest::REFUSED, AgentRequest::FAILED])->count(),
            ],
            'filters' => ['show' => $filters['show'] ?? null],
            'activity' => fn () => (clone $asked)->with('user:id,name')
                ->when(($filters['show'] ?? null) === 'writes', fn (Builder $query) => $query->where('writes', true))
                ->when(($filters['show'] ?? null) === 'refused', fn (Builder $query) => $query->whereIn('outcome', [AgentRequest::REFUSED, AgentRequest::FAILED]))
                ->latest('id')->limit(self::RECENT)->get()
                ->map(fn (AgentRequest $entry): array => [
                    ...$entry->only(['id', 'agent', 'tool', 'writes', 'outcome', 'message', 'reference', 'duration_ms', 'arguments']),
                    'outcome_label' => AgentRequest::OUTCOMES[$entry->outcome], 'person' => $entry->user?->name, 'at' => $entry->created_at->toIso8601String(),
                ])->all(),
            'tools' => fn (): array => $this->tools(),
            'registers' => fn (): array => array_map(fn (array $register): string => $register['label'], RecordCatalogue::describe()),
        ]);
    }

    /** The key is answered once and kept nowhere: not in the session, not in the history. */
    public function store(StoreAgentAccessRequest $request): JsonResponse
    {
        $user = $request->user();
        $laboratory = $request->laboratory();
        $granted = DB::transaction(function () use ($request, $user, $laboratory) {
            $granted = $this->access->grant($user, $laboratory, $request->validated('name'), $request->boolean('writes'), $request->integer('days'));
            $this->remember($user, 'created', 'Deu acesso a um agente', $granted->accessToken, $laboratory->id);

            return $granted;
        });

        return response()->json([
            'key' => $granted->plainTextToken, 'name' => $granted->accessToken->name, 'expires_at' => $granted->accessToken->expires_at->toIso8601String(),
        ], 201, ['Cache-Control' => 'no-store, private']);
    }

    public function destroy(Request $request, int $access): RedirectResponse
    {
        $user = $request->user();
        $labId = $this->laboratory->activeLabId();
        $token = $this->access->inLaboratory($labId)->findOrFail($access);
        abort_if($request->session()->has('impersonate'), 403);
        abort_unless((int) $token->tokenable_id === $user->id || $user->can(AgentAccess::MANAGE), 403);

        DB::transaction(function () use ($user, $token, $labId): void {
            $this->remember($user, 'deleted', 'Terminou o acesso de um agente', $token, $labId);
            $token->delete();
        });

        return back()->with('success', "O acesso «{$token->name}» terminou. O agente deixou de conseguir entrar.");
    }

    /** The PDF an agent was given the address of. The address is signed and short-lived, and the access behind it must still stand. */
    public function document(Request $request, StaffRoute $door): HttpResponse
    {
        $asked = $request->validate([
            'type' => ['required', 'in:'.implode(',', RecordCatalogue::printable())],
            'id' => ['required', 'string', 'regex:/^\d{1,18}$/'],
            'access' => ['required', 'integer'],
        ]);
        $token = PersonalAccessToken::query()->find($asked['access']);
        $laboratory = $token?->expires_at?->isFuture() ? $this->access->laboratory($token) : null;
        abort_unless($laboratory, 403, 'Este acesso deixou de servir.');

        [$route, $parameters] = RecordCatalogue::document($asked['type'], $asked['id']);
        $response = $door->file($token->tokenable, $laboratory, $route, $parameters);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex');

        return $response;
    }

    /** @return list<array<string, mixed>> */
    private function accesses(User $user, int $labId, bool $everyone): array
    {
        $recent = AgentRequest::query()->where('lab_id', $labId)->where('created_at', '>=', now()->subDays(30))->groupBy('token_id')->selectRaw('token_id, count(*) as total')->pluck('total', 'token_id');

        return $this->access->inLaboratory($labId)->when(! $everyone, fn (Builder $query) => $query->where('tokenable_id', $user->id))
            ->with('tokenable')->latest('id')->get()
            ->map(fn (PersonalAccessToken $token): array => [
                'id' => $token->id, 'name' => $token->name, 'person' => $token->tokenable?->name, 'mine' => (int) $token->tokenable_id === $user->id,
                'writes' => AgentAccess::writes($token), 'created_at' => $token->created_at->toIso8601String(),
                'expires_at' => $token->expires_at?->toIso8601String(), 'last_used_at' => $token->last_used_at?->toIso8601String(),
                'state' => match (true) {
                    (bool) $token->expires_at?->isPast() => 'expired',
                    $this->access->laboratory($token) === null => 'blocked',
                    default => 'active',
                },
                'requests' => (int) ($recent[$token->id] ?? 0),
            ])->all();
    }

    /** @return list<array{name: string, title: string, about: string, writes: bool}> */
    private function tools(): array
    {
        return class_exists(Server::class) ? array_map(function (string $class): array {
            $tool = app($class);

            return ['name' => $tool->name(), 'title' => $tool->title(), 'about' => $tool->description(), 'writes' => $tool instanceof WritingTool];
        }, LaboratoryServer::TOOLS) : [];
    }

    private function remember(User $user, string $event, string $description, PersonalAccessToken $token, int $labId): void
    {
        activity(self::LOG)->causedBy($user)->performedOn($user)->event($event)->withProperties([
            'lab_id' => $labId, 'agent' => $token->name, 'token_id' => $token->id, 'person_id' => (int) $token->tokenable_id,
            'writes' => AgentAccess::writes($token), 'expires_at' => $token->expires_at?->toIso8601String(),
        ])->log($description);
    }
}
