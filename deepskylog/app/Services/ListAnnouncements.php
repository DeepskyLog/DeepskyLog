<?php

namespace App\Services;

use App\Console\Commands\RepairMessageUsernames;
use App\Models\Message;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The broadcasts with which the old site announces a new public observing
 * list ('Public list created with name … by …', its lib/lists.php). They link
 * to the list and, with 'Send message to', to its owner: that link holds the
 * only username in them. Once the owner's account is gone, so are the list and
 * the observer to write to.
 */
class ListAnnouncements
{
    /**
     * The username of the owner of the list the message announces, '' when it
     * names none.
     */
    public static function ownerIn(?string $html): string
    {
        if (! preg_match('/indexAction=new_message&(?:amp;)?receiver=([^&"]*)/', (string) $html, $match)) {
            return '';
        }

        // Some old names were stored HTML-encoded (Torbj&ouml;rn)
        return RepairMessageUsernames::repairedName(urldecode($match[1]));
    }

    /**
     * All announcements, with the username of the owner of the list as owner.
     *
     * @return Collection<int, object{id: int, subject: ?string, date: ?string, owner: string}>
     */
    public static function all(): Collection
    {
        return DB::table('messages')
            ->where('sender', 'DeepskyLog')
            ->where('receiver', 'all')
            ->where('message', 'like', '%indexAction=listaction%')
            ->orderBy('id')
            ->get(['id', 'subject', 'message', 'date'])
            ->map(fn ($row) => (object) [
                'id' => (int) $row->id, 'subject' => $row->subject, 'date' => $row->date, 'owner' => self::ownerIn($row->message),
            ]);
    }

    /**
     * Delete the announcements of the lists of an observer.
     */
    public static function deleteOf(string $username): int
    {
        $username = mb_strtolower($username);
        if ($username === '') {
            return 0;
        }

        return self::delete(self::all()->filter(fn ($row) => mb_strtolower($row->owner) === $username)->pluck('id'));
    }

    /**
     * Delete these messages for everybody, with their read and deleted marks.
     *
     * @param  Collection<int, int>  $ids
     */
    public static function delete(Collection $ids): int
    {
        if ($ids->isEmpty()) {
            return 0;
        }

        DB::transaction(function () use ($ids) {
            foreach ($ids->chunk(500) as $chunk) {
                foreach (['messages_read', 'messages_deleted', 'messages'] as $table) {
                    DB::table($table)->whereIn('id', $chunk->all())->delete();
                }
            }
        });
        // A mass delete has no model events, and the messages were unread for some
        Message::forgetAllUnreadCounts();

        return $ids->count();
    }
}
