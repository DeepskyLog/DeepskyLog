<?php

use App\Actions\Jetstream\DeleteUser;
use App\Models\Message;
use App\Models\User;
use App\Services\ListAnnouncements;
use Database\Seeders\GroupSeeder;
use Illuminate\Support\Facades\DB;

function announceList(string $owner, string $list, array $attributes = []): int
{
    return Message::create($attributes + [
        'sender' => 'DeepskyLog', 'receiver' => 'all', 'date' => '2024-01-01 20:00:00',
        'subject' => "Public list created with name {$list} by Somebody",
        'message' => 'A new public list is available in DeepskyLog.<br /><br />Go to <a href="http://www.deepskylog.org/index.php?indexAction=listaction&amp;activateList=true&amp;listname='.urlencode($list).'">'.$list.'</a><br /><br />Send message to <a href="http://www.deepskylog.org/index.php?indexAction=new_message&amp;receiver='.urlencode($owner).'&amp;subject=Re:%20'.urlencode($list).'">Somebody</a>',
    ])->id;
}

beforeEach(fn () => $this->seed(GroupSeeder::class));

it('deletes the announcements of the lists of a deleted account for everybody', function () {
    $user = User::factory()->create(['username' => 'Jan De Smet']);
    $reader = User::factory()->create(['username' => 'reader']);
    User::factory()->create(['username' => 'Jan']);

    $gone = announceList('jan de smet', 'Doubles');
    $kept = [
        announceList('Jan', 'Jan De Smet'),
        // What an observer wrote themselves stays, also when it quotes an announcement
        announceList('Jan De Smet', 'Doubles', ['sender' => 'Jan']),
        Message::create(['sender' => 'DeepskyLog', 'receiver' => 'all', 'subject' => 'News', 'message' => 'By Jan De Smet', 'date' => now()])->id,
    ];
    DB::table('messages_read')->insert(['id' => $gone, 'receiver' => 'other']);
    expect(Message::getNumberOfUnreadMails('reader'))->toBe(4);

    app(DeleteUser::class)->delete($user);

    expect(DB::table('messages')->orderBy('id')->pluck('id')->all())->toBe($kept)
        ->and(DB::table('messages_read')->where('id', $gone)->exists())->toBeFalse()
        ->and(Message::getNumberOfUnreadMails('reader'))->toBe(3);
});

it('reads owners stored HTML-encoded', function () {
    expect(ListAnnouncements::ownerIn('<a href="index.php?indexAction=new_message&amp;receiver=Torbj%26ouml%3Brn+Holmqvist&amp;subject=x">'))
        ->toBe('Torbjörn Holmqvist')
        ->and(ListAnnouncements::ownerIn('no link'))->toBe('');
});

it('cleans up the announcements of accounts deleted before', function () {
    User::factory()->create(['username' => 'Torbjörn']);
    $kept = [announceList('torbj&ouml;rn', 'A'), announceList('', 'B')];
    announceList('gone', 'C');

    $this->artisan('messages:delete-orphaned-list-announcements')->assertSuccessful();
    expect(DB::table('messages')->count())->toBe(3);

    $this->artisan('messages:delete-orphaned-list-announcements --apply')->assertSuccessful();
    expect(DB::table('messages')->orderBy('id')->pluck('id')->all())->toBe($kept);
});
