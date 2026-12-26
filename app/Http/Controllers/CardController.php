<?php

namespace App\Http\Controllers;

use App\Models\Board;
use App\Models\Card;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class CardController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'board_id' => ['required', 'integer', 'exists:boards,id'],
            'card_list_id' => ['required', 'integer', Rule::exists('card_lists', 'id')->where('board_id', $request->integer('board_id'))],
            'title' => ['required', 'string', 'max:255'],
        ]);
        abort_unless(Board::query()->findOrFail($data['board_id'])->isOpenTo($request->user()), 403);

        Card::create([...$data, 'user_id' => $request->user()->id]);

        return redirect()->back();
    }

    public function update(Request $request, Card $card): RedirectResponse
    {
        abort_unless($card->board->isOpenTo($request->user()), 403);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'members' => ['sometimes', 'array', 'max:100'],
            'members.*.user_id.value' => ['required', 'integer', 'distinct', 'exists:users,id'],
            'members.*.is_responsible' => ['boolean'],
        ], [
            'members.*.user_id.value.required' => 'Escolha a pessoa ou retire a linha.',
            'members.*.user_id.value.distinct' => 'Esta pessoa já está na lista.',
        ]);

        DB::transaction(function () use ($request, $card, $data): void {
            $card->update(collect($data)->only(['title', 'description'])->all());

            // Renaming a card in the list sends no members: those already named stay.
            if ($request->has('members')) {
                $card->members()->delete();
                $card->members()->createMany(collect($data['members'] ?? [])->map(fn (array $member): array => [
                    'user_id' => $member['user_id']['value'],
                    'is_responsible' => (bool) ($member['is_responsible'] ?? false),
                ])->all());
            }
        });

        return $request->has('members')
            ? to_route('boards.show', ['board' => $card->board_id])
            : redirect()->back();
    }

    public function move(Request $request, Card $card): RedirectResponse
    {
        abort_unless($card->board->isOpenTo($request->user()), 403);

        $data = $request->validate([
            'cardListId' => ['required', 'integer', Rule::exists('card_lists', 'id')->where('board_id', $card->board_id)],
            'position' => ['required', 'numeric'],
        ]);

        $card->update([
            'card_list_id' => $data['cardListId'],
            'position' => round($data['position'], 5),
        ]);

        return redirect()->back();
    }

    public function destroy(Request $request, Card $card): RedirectResponse
    {
        abort_unless($card->board->isOpenTo($request->user()), 403);

        $card->delete();

        return to_route('boards.show', ['board' => $card->board_id])->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_deleted'),
            ],
        ]);
    }
}
