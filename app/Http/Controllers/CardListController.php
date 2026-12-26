<?php

namespace App\Http\Controllers;

use App\Models\Board;
use App\Models\CardList;

class CardListController extends Controller
{
    public function store(Board $board)
    {
        abort_unless($board->isOpenTo(request()->user()), 403);

        request()->validate([
            'name' => ['required', 'string', 'max:255'],
        ]);

        CardList::create([
            'board_id' => $board->id,
            'user_id' => auth()->id(),
            'name' => request('name'),
        ]);

        return redirect()->back();
    }

    public function destroy(Board $board, CardList $list)
    {
        abort_unless($board->user_id === auth()->id(), 403);
        abort_unless($list->board_id === $board->id, 404);

        $list->delete();

        return to_route('boards.show', ['board' => $list->board_id])->with([
            'toast' => [
                'title' => trans('gestlab.toasts.notification'),
                'message' => trans('gestlab.toasts.record_successfully_deleted'),
            ],
        ]);
    }
}
