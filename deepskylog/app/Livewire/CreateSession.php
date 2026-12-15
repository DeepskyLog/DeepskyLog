<?php

namespace App\Livewire;

use App\Jobs\BuildSessionCopies;
use App\Jobs\SendSessionInvitations;
use App\Models\Location;
use App\Models\MessageBlock;
use App\Models\ObservationSession;
use App\Models\User;
use App\Services\SessionObservationLinker;
use App\Services\Weather\NightWeather;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Component;
use Livewire\WithFileUploads;

class CreateSession extends Component
{
    use WithFileUploads;

    public $session;

    public $name;

    public $observer;

    // Array of additional (legacy) observers for this session (usernames)
    public $otherObservers = [];

    public $locationid;

    public $begindate;

    public $enddate;

    public $weather;

    public $equipment;

    public $comments;

    public $active = 1;

    public $photo;
    public $sessionPreview;

    public function mount($session = null)
    {
        if ($session) {
            abort_unless($session->canBeEditedBy(Auth::user()), 403);

            $this->session = $session;
            // Decode any stored HTML entities so the edit form shows human-readable characters
            $this->name = ! empty($session->name) ? html_entity_decode($session->name, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $session->name;
            $this->observer = $session->observerid;
            // Load other observers from legacy pivot table (returns array of usernames)
            $this->otherObservers = method_exists($session, 'otherObservers') ? $session->otherObservers() : [];
            $this->locationid = $session->locationid;
            // Ensure we expose only the date portion (YYYY-MM-DD) to the datepickers
            try {
                if (! empty($session->begindate)) {
                    // Stored values are saved as 'Y-m-d H:i:s'. Parse with explicit format to avoid timezone inference
                    $dt = Carbon::createFromFormat('Y-m-d H:i:s', $session->begindate);
                    $this->begindate = $dt ? $dt->toDateString() : Carbon::parse($session->begindate)->toDateString();
                } else {
                    $this->begindate = null;
                }
            } catch (\Throwable $e) {
                $this->begindate = $session->begindate;
            }

            try {
                if (! empty($session->enddate)) {
                    $dt = Carbon::createFromFormat('Y-m-d H:i:s', $session->enddate);
                    $this->enddate = $dt ? $dt->toDateString() : Carbon::parse($session->enddate)->toDateString();
                } else {
                    $this->enddate = null;
                }
            } catch (\Throwable $e) {
                $this->enddate = $session->enddate;
            }
            $this->weather = ! empty($session->weather) ? html_entity_decode($session->weather, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $session->weather;
            $this->equipment = ! empty($session->equipment) ? html_entity_decode($session->equipment, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $session->equipment;
            $this->comments = ! empty($session->comments) ? html_entity_decode($session->comments, ENT_QUOTES | ENT_HTML5, 'UTF-8') : $session->comments;
            $this->active = $session->active;
            // Compute a preview URL for the session image so the edit/adapt form can show
            // images stored under public/images/sessions/{id}.* or the legacy storage path.
            $this->sessionPreview = null;
            try {
                if (! empty($session->id)) {
                    $sessionImageDir = public_path('images/sessions');
                    $found = null;
                    if (is_dir($sessionImageDir)) {
                        $patterns = [
                            $sessionImageDir.'/'.$session->id.'.jpg',
                            $sessionImageDir.'/'.$session->id.'.jpeg',
                            $sessionImageDir.'/'.$session->id.'.png',
                            $sessionImageDir.'/'.$session->id.'.gif',
                        ];
                        foreach ($patterns as $p) {
                            if (file_exists($p)) {
                                $found = asset('/images/sessions/'.basename($p));
                                break;
                            }
                        }

                        if (empty($found)) {
                            $glob = glob($sessionImageDir.'/'.$session->id.'.*');
                            if (! empty($glob)) {
                                $found = asset('/images/sessions/'.basename($glob[0]));
                            }
                        }
                    }

                    if (empty($found) && ! empty($session->picture)) {
                        $found = asset('storage/'.ltrim($session->picture, '/'));
                    }

                    $this->sessionPreview = $found;
                }
            } catch (\Throwable $e) {
                $this->sessionPreview = null;
            }
        } else {
            $this->observer = Auth::user()->username ?? null;
        }
    }

    /**
     * The weather of the session's nights from Open-Meteo's historical
     * archive (NightWeather), sent to the browser, which adds it to the
     * weather field. A session with stored times keeps them while its dates
     * are not changed; otherwise the dates of the form give the nights.
     */
    public function fillWeather(): void
    {
        $this->resetErrorBag('weather');
        $date = fn ($value) => preg_match('/^(\d{4}-\d{2}-\d{2})/', (string) $value, $m) ? $m[1] : null;
        $begin = $date($this->begindate);
        $end = $date($this->enddate) ?? $begin;
        if ($begin === null || empty($this->locationid)) {
            $this->addError('weather', __('Choose the location and the dates first.'));

            return;
        }

        $stored = $this->session;
        $keepTimes = $stored && $date($stored->getRawOriginal('begindate')) === $begin && $date($stored->getRawOriginal('enddate')) === $end;
        $session = new ObservationSession();
        $session->setRawAttributes([
            'locationid' => $this->locationid,
            'begindate' => $keepTimes ? $stored->getRawOriginal('begindate') : $begin.' 00:00:00',
            'enddate' => $keepTimes ? $stored->getRawOriginal('enddate') : $end.' 23:59:59',
        ]);

        $nights = NightWeather::appliesToSession($session) ? NightWeather::forSession($session) : null;
        if ($nights === null) {
            $this->addError('weather', __('No weather is known for these nights yet: the archive holds a night a few days later.'));

            return;
        }

        $this->dispatch('session-weather-filled', html: NightWeather::text($nights));
    }

    public function render()
    {
        $update = (bool) $this->session;

        // When showing the create form (not updating an existing session),
        // surface any inactive sessions (copies created for this observer)
        // so they can be adapted or deleted.
        $inactiveSessions = collect();
        try {
            if (! $update && Auth::check()) {
                $username = Auth::user()->username;
                $inactiveSessions = ObservationSession::where('observerid', $username)
                    ->where('active', 0)
                    ->orderByDesc('id')
                    ->get();
            }
        } catch (\Throwable $e) {
            // non-fatal: log and continue with empty collection
            report($e);
            $inactiveSessions = collect();
        }

        return view('livewire.create-session', [
            'update' => $update,
            'inactiveSessions' => $inactiveSessions,
        ]);
    }

    /**
     * The co-observers the session has now (none for a new session).
     *
     * @return list<string>
     */
    private function storedOtherObservers(): array
    {
        return $this->session ? array_values(array_map('strval', $this->session->otherObservers())) : [];
    }

    /**
     * Whether the location may be the session's: one of its observer's
     * locations, or the location it already has.
     */
    private function isAllowedLocation(mixed $locationId): bool
    {
        if ($this->session && (int) $locationId === (int) $this->session->locationid) {
            return true;
        }
        $owner = User::where('username', $this->observer)->value('id');

        return $owner !== null && Location::where('id', (int) $locationId)->where('user_id', $owner)->exists();
    }

    /**
     * The co-observers without those who blocked the one saving the session
     * or its observer.
     *
     * @return list<string>
     */
    private function allowedOtherObservers(): array
    {
        $names = array_values(array_unique(array_map('strval', is_array($this->otherObservers) ? $this->otherObservers : [])));
        $actors = User::whereIn('username', array_filter([Auth::user()?->username, $this->observer]))->pluck('id')->all();
        if ($names === [] || $actors === []) {
            return $names;
        }
        $blocking = User::whereIn('username', $names)
            ->whereIn('id', MessageBlock::whereIn('blocked_user_id', $actors)->select('user_id'))
            ->pluck('username')
            ->map(fn ($u) => mb_strtolower($u))
            ->all();

        return array_values(array_filter($names, fn ($name) => ! in_array(mb_strtolower($name), $blocking, true)));
    }

    public function save()
    {
        // Debug: log raw incoming date values to diagnose timezone/format issues
        try {
            Log::info('CreateSession.save raw dates', ['begindate_raw' => $this->begindate, 'enddate_raw' => $this->enddate]);
        } catch (\Throwable $e) {
            // ignore logging failures
        }

        // The observer is not in the form: a session stays with its observer,
        // and a new one belongs to whoever creates it.
        if ($this->session) {
            abort_unless($this->session->canBeEditedBy(Auth::user()), 403);
            $this->observer = $this->session->observerid;
        } else {
            $this->observer = Auth::user()->username;
        }

        $data = $this->validate([
            'name' => 'required|min:3|max:200',
            'observer' => 'nullable|exists:users,username',
            // One of the session observer's locations, or the one it has.
            'locationid' => ['required', 'integer', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! $this->isAllowedLocation($value)) {
                    $fail('validation.exists')->translate();
                }
            }],
            'begindate' => 'required|date',
            'enddate' => 'required|date',
            'weather' => 'nullable|string',
            'equipment' => 'nullable|string',
            'comments' => 'nullable|string',
            'active' => 'nullable|boolean',
            'otherObservers' => 'nullable|array',
            'photo' => 'nullable|image|max:4096',
            // An observer with an account, or one the session already holds
            // (old sessions name observers without one).
            'otherObservers.*' => ['string', function (string $attribute, mixed $value, \Closure $fail): void {
                if (! in_array($value, $this->storedOtherObservers(), true) && ! User::where('username', $value)->exists()) {
                    $fail('validation.exists')->translate();
                }
            }],
        ]);

        // An observer who blocked the one saving the session or its observer
        // gets no copy, no links and no invitation (left out without a word,
        // as the invitations already did).
        $this->otherObservers = $this->allowedOtherObservers();

        // Normalize date-only inputs into full datetime strings (midnight) so datetime DB columns are populated correctly
        if (! empty($this->begindate)) {
            try {
                // Some datetime pickers emit ISO strings with timezone. Extract the YYYY-MM-DD prefix
                $raw = (string) $this->begindate;
                if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $raw, $m)) {
                    $datePart = $m[1];
                    $this->begindate = $datePart.' 00:00:00';
                }
            } catch (\Throwable $e) {
                // leave as-is
            }
        }

        if (! empty($this->enddate)) {
            try {
                $raw = (string) $this->enddate;
                if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $raw, $m)) {
                    $datePart = $m[1];
                    $this->enddate = $datePart.' 23:59:59';
                }
            } catch (\Throwable $e) {
                // leave as-is
            }
        }

        // Ensure enddate is not before begindate
        try {
            if (! empty($this->begindate) && ! empty($this->enddate)) {
                $begin = \Carbon\Carbon::parse($this->begindate);
                $end = \Carbon\Carbon::parse($this->enddate);
                if ($end->lt($begin)) {
                    $this->addError('enddate', __('The end date must be the same as or after the begin date.'));
                    return null;
                }
            }
        } catch (\Throwable $e) {
            // If parsing fails, let existing validation handle incorrect formats
        }

        if ($this->session) {
            // Participants before this edit, to find the observers who were added.
            $previousParticipants = SessionObservationLinker::participants($this->session);

            // If we're updating an existing inactive session (draft), activate it
            $activeToSave = $this->session->active == 0 ? 1 : ($this->active ?? $this->session->active);

            $this->session->update([
                'name' => $this->name,
                'observerid' => $this->observer,
                'locationid' => $this->locationid,
                'begindate' => $this->begindate,
                'enddate' => $this->enddate,
                'weather' => $this->weather ?? '',
                'equipment' => $this->equipment ?? '',
                'comments' => $this->comments,
                'active' => $activeToSave,
            ]);

            // The translation caches are cleared by ObservationSession::saved.

            // Keep component state in sync
            $this->session->active = $activeToSave;
            $this->active = $activeToSave;

            // Sync legacy sessionObservers pivot table
            try {
                DB::table('sessionObservers')->where('sessionid', $this->session->id)->delete();
                $rows = [];
                if (! empty($this->otherObservers) && is_array($this->otherObservers)) {
                    foreach (array_values(array_unique($this->otherObservers)) as $uname) {
                        // skip primary observer
                        if ($uname === $this->observer) {
                            continue;
                        }
                        $rows[] = ['sessionid' => $this->session->id, 'observer' => $uname];
                    }
                }
                if (! empty($rows)) {
                    DB::table('sessionObservers')->insert($rows);
                }
            } catch (\Throwable $e) {
                // non-fatal: log and continue
                report($e);
            }

            // The dates or observers may have changed: relink the observations, and
            // give the added observers a copy of the session and an invitation.
            try {
                SessionObservationLinker::syncSession($this->session);

                $participants = SessionObservationLinker::participants($this->session);
                $added = array_values(array_diff($participants, $previousParticipants));
                if (! empty($added)) {
                    BuildSessionCopies::dispatch($this->session->id, $participants, $added);

                    $creator = auth()->user()->username ?? null;
                    $invitees = array_values(array_filter($added, fn ($u) => $u !== $creator));
                    if (! empty($invitees)) {
                        SendSessionInvitations::dispatch($this->session->id, $invitees, $creator ?? ($this->observer ?? 'admin'));
                    }
                }
            } catch (\Throwable $e) {
                report($e);
            }

            // Handle photo upload for update: store on the public disk and persist path to DB
            try {
                if ($this->photo) {
                    $ext = $this->photo->extension();
                    $filename = $this->session->id.'.'.$ext;

                    // Remove any previous storage-based image path on this session
                    try {
                        if (! empty($this->session->picture)) {
                            $old = 'public/'.ltrim($this->session->picture, '/');
                            if (\Storage::exists($old)) {
                                \Storage::delete($old);
                            }
                        }
                    } catch (\Throwable $e) {
                        // ignore
                    }

                    // Store file to storage/app/public/photos/sessions/{filename}
                    $path = $this->photo->storePubliclyAs('photos/sessions', $filename, 'public');

                    // Persist path on model (so SessionController can use asset('storage/...'))
                    $this->session->picture = $path;
                    $this->session->save();
                }
            } catch (\Throwable $e) {
                report($e);
            }

            session()->flash('message', __('Session updated successfully.'));

            $user = User::where('username', $this->session->observerid)->first();
            $userSlug = $user ? $user->slug : $this->session->observerid;
            $sessionParam = $this->session->slug ?? $this->session->id;

            return redirect()->route('session.show', [$userSlug, $sessionParam]);
        }

        $session = ObservationSession::create([
            'name' => $this->name,
            'observerid' => $this->observer,
            'locationid' => $this->locationid,
            'begindate' => $this->begindate,
            'enddate' => $this->enddate,
            'weather' => $this->weather ?? '',
            'equipment' => $this->equipment ?? '',
            'comments' => $this->comments,
            'language' => ObservationSession::languageOf(Auth::user()),
            'active' => $this->active,
        ]);

        // Persist uploaded photo for the new session (only creator's session gets the image)
        try {
            if ($this->photo) {
                $ext = $this->photo->extension();
                $filename = $session->id.'.'.$ext;
                $path = $this->photo->storePubliclyAs('photos/sessions', $filename, 'public');
                $session->picture = $path;
                $session->save();
            }
        } catch (\Throwable $e) {
            report($e);
        }

        // Persist other observers to legacy pivot table
        try {
            DB::table('sessionObservers')->where('sessionid', $session->id)->delete();
            $rows = [];
            if (! empty($this->otherObservers) && is_array($this->otherObservers)) {
                foreach (array_values(array_unique($this->otherObservers)) as $uname) {
                    if ($uname === $this->observer) {
                        continue;
                    }
                    $rows[] = ['sessionid' => $session->id, 'observer' => $uname];
                }
            }
            if (! empty($rows)) {
                DB::table('sessionObservers')->insert($rows);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        // Dispatch job to build per-user copies and populate sessionObservations asynchronously
        try {
            $participants = array_values(array_unique(array_filter(array_merge([$this->observer], is_array($this->otherObservers) ? $this->otherObservers : []))));
            BuildSessionCopies::dispatch($session->id, $participants);
        } catch (\Throwable $e) {
            report($e);
        }

        // Dispatch invitation messages to participants (asynchronous)
        // Do not send an invitation to the creator of the session — only to the other observers.
        try {
            $sender = auth()->user()->username ?? ($this->observer ?? 'admin');
            $creator = auth()->user() ? auth()->user()->username : null;
            // Exclude the creator from invitees (if we can determine the creator)
            $invitees = $participants;
            if (! empty($creator)) {
                $invitees = array_values(array_filter($participants, function ($u) use ($creator) {
                    return $u !== $creator;
                }));
            }

            if (! empty($invitees)) {
                SendSessionInvitations::dispatch($session->id, $invitees, $sender);
            }
        } catch (\Throwable $e) {
            report($e);
        }

        session()->flash('message', __('Session created successfully.'));

        $user = User::where('username', $session->observerid)->first();
        $userSlug = $user ? $user->slug : $session->observerid;
        $sessionParam = $session->slug ?? $session->id;

        return redirect()->route('session.show', [$userSlug, $sessionParam]);
    }
}
