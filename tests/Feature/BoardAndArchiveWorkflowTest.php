<?php

namespace Tests\Feature;

use App\Models\ArchivedDocument;
use App\Models\Board;
use App\Models\Card;
use App\Models\CardList;
use App\Models\Message;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class BoardAndArchiveWorkflowTest extends TestCase
{
    use DatabaseTransactions;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->create(['is_active' => true]);
        $this->owner->assignRole(Role::findOrCreate('admin', 'web'));
        $this->actingAs($this->owner);
    }

    public function test_a_board_is_created_changed_and_deleted(): void
    {
        $board = $this->board();
        $this->assertSame('BeakerIcon', $board->icon);

        $this->put(route('boards.update', $board), [...$board->only(['name', 'bgcolor', 'iconcolor', 'icon']), 'name' => 'Turno da tarde'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $page = $this->get(route('boards', ['search' => 'TARDE']))->assertOk()->viewData('page');
        $this->assertSame('Turno da tarde', data_get($page, 'props.record.data.0.name'));
        $this->assertNotNull(data_get($page, 'props.record.data.0.created_at'));

        $this->get(route('boards.destroy', ['recordIds' => [$board->id]]))->assertRedirect(route('boards'));
        $this->assertModelMissing($board);
    }

    public function test_cards_move_between_lists_and_keep_their_people_when_renamed(): void
    {
        $board = $this->board();
        [$todo, $done] = [$this->listOn($board, 'Por fazer'), $this->listOn($board, 'Feito')];
        [$first, $second] = [$this->cardOn($todo, 'Calibrar balança'), $this->cardOn($todo, 'Rever ficha')];
        $this->assertGreaterThan($first->position, $second->position);
        $colleague = User::factory()->create();

        $this->put(route('cards.update', $first), [
            'title' => $first->title, 'description' => 'Antes das 10h',
            'members' => [['user_id' => ['value' => $colleague->id], 'is_responsible' => true]],
        ])->assertRedirect(route('boards.show', $board))->assertSessionHasNoErrors();
        $this->put(route('cards.update', $first), ['title' => 'Calibrar a balança 2'])->assertRedirect()->assertSessionHasNoErrors();

        $first->refresh();
        $this->assertSame(['Calibrar a balança 2', 'Antes das 10h'], [$first->title, $first->description]);
        $this->assertSame([[$colleague->id, true]], $first->members()->get()->map(fn ($member): array => [$member->user_id, $member->is_responsible])->all());

        $this->put(route('cards.update', $first), ['title' => 'x', 'members' => [['user_id' => null, 'is_responsible' => false]]])
            ->assertSessionHasErrors(['members.0.user_id.value' => 'Escolha a pessoa ou retire a linha.']);

        $this->put(route('cards.move', $second), ['cardListId' => $done->id, 'position' => 30000])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame($done->id, $second->refresh()->card_list_id);

        $this->delete(route('cards.destroy', $second))->assertRedirect(route('boards.show', $board));
        $this->delete(route('cardLists.destroy', [$board, $todo]))->assertRedirect(route('boards.show', $board));
        $this->assertModelMissing($first);
    }

    public function test_positions_are_spread_out_again_once_there_is_no_room_left(): void
    {
        $list = $this->listOn($this->board(), 'Por fazer');
        [$first, $second, $third] = [$this->cardOn($list, 'A'), $this->cardOn($list, 'B'), $this->cardOn($list, 'C')];

        $this->put(route('cards.move', $third), ['cardListId' => $list->id, 'position' => 0.00001])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame([$third->id, $first->id, $second->id], $list->cards()->orderBy('position')->pluck('id')->all());
        $this->assertSame([60000.0, 120000.0, 180000.0], $list->cards()->orderBy('position')->pluck('position')->map(fn ($position): float => (float) $position)->all());
    }

    public function test_a_board_opens_only_to_its_owner_and_the_people_on_its_cards(): void
    {
        $board = $this->board();
        $list = $this->listOn($board, 'Por fazer');
        $card = $this->cardOn($list, 'Calibrar balança');
        $elsewhere = $this->listOn($this->board(), 'Outro quadro');
        $member = User::factory()->create(['is_active' => true]);
        $stranger = User::factory()->create(['is_active' => true]);
        $card->members()->create(['user_id' => $member->id, 'is_responsible' => false]);

        $this->put(route('cards.move', $card), ['cardListId' => $elsewhere->id, 'position' => 1])->assertSessionHasErrors('cardListId');

        $this->actingAs($member)->get(route('boards.show', $board))->assertOk();
        $this->put(route('cards.update', $card), ['title' => 'Feito'])->assertRedirect()->assertSessionHasNoErrors();
        $this->put(route('boards.update', $board), ['name' => 'Meu'])->assertForbidden();
        $this->get(route('boards.destroy', ['recordIds' => [$board->id]]))->assertNotFound();
        $this->delete(route('cardLists.destroy', [$board, $list]))->assertForbidden();

        $this->actingAs($stranger)->get(route('boards.show', $board))->assertForbidden();
        $this->put(route('cards.update', $card), ['title' => 'Intruso'])->assertForbidden();
        $this->delete(route('cards.destroy', $card))->assertForbidden();
        $this->post(route('cards.store'), ['board_id' => $board->id, 'card_list_id' => $list->id, 'title' => 'Intruso'])->assertForbidden();
        $this->assertSame('Feito', $card->refresh()->title);
    }

    public function test_an_archived_document_keeps_its_file_while_it_can_be_restored(): void
    {
        Storage::fake();

        $this->post(route('archived_documents.store'), ['title' => 'Certificado 2019'])->assertSessionHasErrors('file');
        $this->post(route('archived_documents.store'), ['title' => 'Certificado 2019', 'file' => UploadedFile::fake()->create('c.pdf', 4, 'application/pdf')])
            ->assertRedirect()->assertSessionHasNoErrors();
        $document = ArchivedDocument::query()->where('title', 'Certificado 2019')->sole();
        $this->get(route('archived_documents.file', $document))->assertOk()->assertDownload('certificado-2019.pdf');

        $this->put(route('archived_documents.update', $document), ['title' => 'Certificado retido'])->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('archived_documents.destroy', ['recordIds' => [$document->id]]))->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('archived_documents.file', $document))->assertNotFound();
        $this->get(route('archived_documents.restore', ['recordIds' => [$document->id]]))->assertRedirect()->assertSessionHasNoErrors();

        $this->get(route('archived_documents.file', $document))->assertOk();
        $this->assertSame('Certificado retido', $document->refresh()->title);
    }

    public function test_a_message_is_sent_read_archived_and_restored_with_its_attachments(): void
    {
        Storage::fake();
        $receiver = User::factory()->create(['is_active' => true]);

        $this->post(route('messages.store'), [
            'receiver_id' => $receiver->id, 'message' => 'Rever o lote 12', 'attachments' => [UploadedFile::fake()->create('nota.pdf', 4, 'application/pdf')],
        ])->assertRedirect()->assertSessionHasNoErrors();
        $message = Message::query()->where('receiver_id', $receiver->id)->sole();
        $this->assertSame($this->owner->id, $message->sender_id);

        $this->put(route('messages.update', $message), ['receiver_id' => $receiver->id, 'message' => 'Rever o lote 13'])->assertRedirect()->assertSessionHasNoErrors();
        $this->get(route('messages.destroy', ['recordIds' => [$message->id]]))->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSoftDeleted($message);
        $this->get(route('messages.restore', ['recordIds' => [$message->id]]))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame('Rever o lote 13', $message->refresh()->message);
        $this->get(route('messages.attachments.show', [$message->id, $message->attachments()->sole()->id]))->assertOk();

        $this->post(route('messages.markAsRead', $message->id))->assertNotFound();
        $this->actingAs($receiver)->post(route('messages.markAsRead', $message->id))->assertRedirect();
        $this->assertNotNull($message->refresh()->read_at);
    }

    private function board(): Board
    {
        $this->post(route('boards.store'), ['name' => 'Turno da manhã', 'description' => '', 'bgcolor' => '#0f766e', 'iconcolor' => '#ffffff', 'icon' => 'BeakerIcon'])
            ->assertRedirect()->assertSessionHasNoErrors();

        return Board::query()->where('user_id', auth()->id())->latest('id')->firstOrFail();
    }

    private function listOn(Board $board, string $name): CardList
    {
        $this->post(route('cardLists.store', $board), ['name' => $name])->assertRedirect()->assertSessionHasNoErrors();

        return $board->lists()->where('name', $name)->sole();
    }

    private function cardOn(CardList $list, string $title): Card
    {
        $this->post(route('cards.store'), ['board_id' => $list->board_id, 'card_list_id' => $list->id, 'title' => $title])->assertRedirect()->assertSessionHasNoErrors();

        return $list->cards()->where('title', $title)->sole();
    }
}
