<?php

namespace App\Models;

use App\Casts\PurifiedHtml;
use App\Traits\ClearsResponseCache;
use Carbon\Carbon;
use Cviebrock\EloquentSluggable\Sluggable;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use App\Models\Observation;
use App\Jobs\ComputeObserverStats;
use App\Jobs\EnqueueComputeCRForUser;
use App\Services\ObserverCountries;
use JoelButcher\Socialstream\HasConnectedAccounts;
use JoelButcher\Socialstream\SetsProfilePhotoFromUrl;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Jetstream\HasProfilePhoto;
use Laravel\Jetstream\HasTeams;
use Laravel\Sanctum\HasApiTokens;
use LevelUp\Experience\Concerns\GiveExperience;
use LevelUp\Experience\Concerns\HasAchievements;

class User extends Authenticatable implements MustVerifyEmail
{
    /** Cache key of the number of observations of each observer, for the ranks. */
    public const OBSERVATION_COUNTS_KEY = 'observers:observation_counts';

    use ClearsResponseCache;
    use GiveExperience;
    use HasAchievements;
    use HasApiTokens;
    use HasConnectedAccounts;
    use HasFactory;
    use HasProfilePhoto {
        profilePhotoUrl as getPhotoUrl;
    }
    use HasTeams;
    use Notifiable;
    use SetsProfilePhotoFromUrl;
    use SetsProfilePhotoFromUrl;
    use Sluggable;
    use TwoFactorAuthenticatable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'username',
        'sendMail',
        'about',
    ];

    /**
     * The attributes that should be hidden for arrays.
     *
     * @var array
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_recovery_codes',
        'two_factor_secret',
        'follow_feed_token',
        'calendar_feed_token',
    ];

    /**
     * The attributes that should be cast to native types.
     *
     * @var array
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'inactivity_deletion_at' => 'datetime',
        'inactivity_final_warning_at' => 'datetime',
        'follow_digest' => 'boolean',
        'follow_digest_sent_at' => 'datetime',
        'clear_night_alert' => 'boolean',
        'clear_night_alert_night' => 'date',
        'session_reminder' => 'boolean',
        'year_review' => 'boolean',
        'year_review_sent_year' => 'integer',
        'partner_search' => 'boolean',
        'detection_threshold' => 'float',
        'detection_threshold_fit' => 'array',
        'use_detection_threshold' => 'boolean',
        'about' => PurifiedHtml::class,
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var array
     */
    protected $appends = [
        'profile_photo_url',
    ];

    /**
     * The order of day and month in the date pickers: American for observers
     * who use inches, as on the observation form.
     */
    public function datePickerFormat(): string
    {
        return $this->showInches ? 'MM/DD/YYYY' : 'DD/MM/YYYY';
    }

    /**
     * Login and session state, and settings that are only read for the
     * logged-in user themself, never appear on a cached page (those are only
     * served to guests), so changing them does not clear the response cache.
     */
    protected function responseCacheIgnoredAttributes(): array
    {
        return [
            'password',
            'remember_token',
            'two_factor_secret',
            'two_factor_recovery_codes',
            'two_factor_confirmed_at',
            'email_verified_at',
            'current_team_id',
            'current_connected_account_id',
            'active_observing_list_id',
            'stdeyepiece',
            'stdinstrumentset',
            'observationlanguage',
            'standardAtlasCode',
            'fstOffset',
            'overviewdsos',
            'lookupdsos',
            'detaildsos',
            'overviewstars',
            'lookupstars',
            'detailstars',
            'atlaspagefont',
            'photosize1',
            'photosize2',
            'overviewFoV',
            'lookupFoV',
            'detailFoV',
            'sendMail',
            'follow_digest',
            'follow_digest_sent_at',
            'follow_feed_token',
            'calendar_feed_token',
            'clear_night_alert',
            'clear_night_alert_night',
            'session_reminder',
            'year_review',
            'year_review_sent_year',
            'partner_search',
            'partner_note',
            'detection_threshold',
            'detection_threshold_fit',
            'use_detection_threshold',
            'showInches',
            'version',
        ];
    }

    /**
     * Return the sluggable configuration array for this model.
     *
     * @return array The sluggable configuration array
     */
    public function sluggable(): array
    {
        return [
            'slug' => [
                'source' => 'name',
            ],
        ];
    }

    /**
     * Get the URL to the user's profile photo.
     *
     * @return Attribute The URL to the user's profile photo
     */
    public function profilePhotoUrl(): Attribute
    {
        return filter_var($this->profile_photo_path, FILTER_VALIDATE_URL)
            ? Attribute::get(fn() => $this->profile_photo_path)
            : $this->getPhotoUrl();
    }

    /**
     * Overrides the method from HasProfilePhoto. Livewire returns the path of an upload
     * even when the disk could not write the file ('throw' => false), so the path is only
     * saved, and the previous photo deleted, once the file is really there.
     *
     * @param  UploadedFile  $photo  The uploaded photo
     * @param  string  $storagePath  The directory on the profile photo disk
     *
     * @throws ValidationException When the photo could not be stored
     */
    public function updateProfilePhoto(UploadedFile $photo, $storagePath = 'profile-photos'): void
    {
        $disk = Storage::disk($this->profilePhotoDisk());
        $path = $photo->storePublicly($storagePath, ['disk' => $this->profilePhotoDisk()]);

        if (! $path || ! $disk->exists($path)) {
            Log::error('Profile photo could not be stored', ['user' => $this->id, 'path' => $path]);

            throw ValidationException::withMessages([
                'photo' => __('The photo could not be saved. Please try again later.'),
            ])->errorBag('updateProfileInformation');
        }

        $previous = $this->profile_photo_path;

        $this->forceFill(['profile_photo_path' => $path])->save();

        if ($previous && ! filter_var($previous, FILTER_VALIDATE_URL)) {
            $disk->delete($previous);
        }
    }

    /**
     * Overrides the methods from HasTeams. Switch the user's context to the given team.
     *
     * @param  mixed  $team  The team to switch to
     * @return bool True if the team was switched, false if the user is not a member of it
     */
    public function switchTeam($team): bool
    {
        // currentTeam() calls switchTeam(personalTeam()), which is null here.
        if (is_null($team)) {
            return false;
        }

        // The team decides the user's rights (Administrators, Database Experts),
        // so only a team the user is a member of may become the active team.
        // Asks the database rather than the teams relation, which may have been
        // loaded before the user was attached to the team.
        if (! $this->ownsTeam($team) && ! $this->teams()->whereKey($team->id)->exists()) {
            return false;
        }

        $this->forceFill([
            'current_team_id' => $team->id,
        ])->save();

        $this->setRelation('currentTeam', $team);

        return true;
    }

    /**
     * Checks whether the user's active team is the team with the given id.
     *
     * Compares the id, not the name: team names can be changed by their owner,
     * so a team renamed to "Administrators" must not grant any role.
     *
     * @param  int  $teamId  One of the Team::OBSERVERS/ADMINISTRATORS/DATABASE_EXPERTS ids
     * @return bool True if the user's active team is that team
     */
    protected function currentTeamIs(int $teamId): bool
    {
        return $this->current_team_id !== null && (int) $this->current_team_id === $teamId;
    }

    /**
     * Checks if the user's active team is the administrators team
     *
     * @return bool True if the user's active team is the administrators team
     */
    public function isAdministrator(): bool
    {
        return $this->currentTeamIs(Team::ADMINISTRATORS);
    }

    /**
     * Checks if the user is a member of the administrators team, whatever role
     * they work in now. Not for permissions: an administrator working in the
     * role of observer has the rights of an observer (isAdministrator(),
     * hasModeratorRole()).
     *
     * @return bool True if the user is a member of the administrators team
     */
    public function hasAdministratorPrivileges(): bool
    {
        // Uses the teams relation, which is loaded once, instead of counting in
        // the database on every call.
        return $this->teams->contains('id', Team::ADMINISTRATORS);
    }

    /**
     * Checks if the user's active team is the team of Database experts
     *
     * @return bool True if the user's active team is the team of Database experts
     */
    public function isDatabaseExpert(): bool
    {
        return $this->currentTeamIs(Team::DATABASE_EXPERTS);
    }

    /**
     * Checks if the user's active team is the team of Observers
     *
     * @return bool True if the user's active team is the team of Observers
     */
    public function isObserver(): bool
    {
        return $this->currentTeamIs(Team::OBSERVERS);
    }

    /**
     * Checks if the user's active team is the administrators team or the team
     * of Database experts: the roles that may change and delete what other
     * observers recorded.
     */
    public function hasModeratorRole(): bool
    {
        return $this->isAdministrator() || $this->isDatabaseExpert();
    }

    /**
     * Returns the copyright information (including the image and the link).
     *
     * @return string The copyright information
     */
    public function getCopyright(): string
    {
        $text = $this->copyright;

        if (strcmp($text, 'Attribution-NoDerivs CC BY-ND') === 0) {
            $copyright = '<a rel="license" href="https://creativecommons.org/licenses/by-nd/4.0/"><img alt="Creative Commons License" style="border-width:0" src="https://i.creativecommons.org/l/by-nd/4.0/88x31.png" /></a><br />This work is licensed under a <a rel="license" href="https://creativecommons.org/licenses/by-nd/4.0/">Creative Commons Attribution-NoDerivatives 4.0 International License</a>.';
        } elseif (strcmp($text, 'Attribution CC BY') === 0) {
            $copyright = '<a rel="license" href="https://creativecommons.org/licenses/by-sa/4.0/"><img alt="Creative Commons License" style="border-width:0" src="https://i.creativecommons.org/l/by-sa/4.0/88x31.png" /></a><br />This work is licensed under a <a rel="license" href="https://creativecommons.org/licenses/by-sa/4.0/">Creative Commons Attribution-ShareAlike 4.0 International License</a>.';
        } elseif (strcmp($text, 'Attribution-NonCommercial CC BY-NC') === 0) {
            $copyright = '<a rel="license" href="https://creativecommons.org/licenses/by-nc/4.0/"><img alt="Creative Commons License" style="border-width:0" src="https://i.creativecommons.org/l/by-nc/4.0/88x31.png" /></a><br />This work is licensed under a <a rel="license" href="https://creativecommons.org/licenses/by-nc/4.0/">Creative Commons Attribution-NonCommercial 4.0 International License</a>.';
        } elseif (strcmp($text, 'Attribution-NonCommercial-ShareAlike CC BY-NC-SA') === 0) {
            $copyright = '<a rel="license" href="https://creativecommons.org/licenses/by-nc-sa/4.0/"><img alt="Creative Commons License" style="border-width:0" src="https://i.creativecommons.org/l/by-nc-sa/4.0/88x31.png" /></a><br />This work is licensed under a <a rel="license" href="https://creativecommons.org/licenses/by-nc-sa/4.0/">Creative Commons Attribution-NonCommercial-ShareAlike 4.0 International License</a>.';
        } elseif (strcmp($text, 'Attribution-NonCommercial-NoDerivs CC BY-NC-ND') === 0) {
            $copyright = '<a rel="license" href="https://creativecommons.org/licenses/by-nc-nd/4.0/"><img alt="Creative Commons License" style="border-width:0" src="https://i.creativecommons.org/l/by-nc-nd/4.0/88x31.png" /></a><br />This work is licensed under a <a rel="license" href="https://creativecommons.org/licenses/by-nc-nd/4.0/">Creative Commons Attribution-NonCommercial-NoDerivatives 4.0 International License</a>.';
        } else {
            // Free text of the observer: printed as HTML by the views, so escape it
            // (old rows hold entities such as &copy;, hence the decode first).
            $copyright = e(html_entity_decode((string) $text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        }

        return $copyright;
    }

    /**
     * Checks if the user is one of the first DeepskyLog users (registered in 2004 or 2005)
     *
     * @return bool True if the user is one of the first DeepskyLog users
     */
    public function isEarlyAdopter(): bool
    {
        $earlyAdopterDate = Carbon::createFromFormat('d/m/Y', '31/12/2005');
        $registrationDate = $this->created_at;

        return $registrationDate->lt($earlyAdopterDate);
    }

    /**
     * Returns the date and the id of the first observation
     *
     * @return array The date and the id of the first observation
     */
    public function firstObservationDate(): array
    {
        $language = app()->getLocale();

        $first = Observation::where('observer_user_id', $this->id)->min('observed_on');

        if ($first === null) {
            return [null, null];
        }

        $date = Carbon::parse($first)->locale($language)->isoFormat('LL');
        $row = Observation::where('observer_user_id', $this->id)
            ->where('observed_on', $first)
            ->orderBy('id')
            ->first();

        return [$date, $row];
    }

    /**
     * Returns the date and the id of the most recent observation
     *
     * @return array The date and the id of the last observation
     */
    public function lastObservationDate(): array
    {
        $language = app()->getLocale();

        $last = Observation::where('observer_user_id', $this->id)->max('observed_on');

        if ($last === null) {
            return [null, null];
        }

        $date = Carbon::parse($last)->locale($language)->isoFormat('LL');
        $row = Observation::where('observer_user_id', $this->id)
            ->where('observed_on', $last)
            ->orderByDesc('id')
            ->first();

        return [$date, $row];
    }

    /**
     * Retrieves the count of observed objects from the specified catalog.
     *
     * @param  string  $catalog  The catalog to retrieve the observed count from.
     * @return int The count of observed objects from the specified catalog.
     */
    public function getObservedCountFromCatalog(string $catalog): int
    {
        return DB::table('objectnames')
            ->join('observations', 'objectnames.objectname', '=', 'observations.target_name')
            ->leftJoin('deepsky_observation_details', 'observations.id', '=', 'deepsky_observation_details.observation_id')
            ->where(function ($sub) {
                $sub->whereNull('deepsky_observation_details.visibility')
                    ->orWhere('deepsky_observation_details.visibility', '!=', 7);
            })
            ->where('observations.observer_username', $this->username)
            ->where('objectnames.catalog', $catalog)
            ->addSelect('objectnames.catindex')->distinct()->get()->count();
    }

    /**
     * Retrieves the count of drawings from the specified catalog.
     *
     * @param  string  $catalog  The catalog to retrieve the drawing count from.
     * @return int The count of drawings from the specified catalog.
     */
    public function getDrawingCountFromCatalog(string $catalog): int
    {
        return DB::table('objectnames')
            ->join('observations', 'objectnames.objectname', '=', 'observations.target_name')
            ->leftJoin('deepsky_observation_details', 'observations.id', '=', 'deepsky_observation_details.observation_id')
            ->where(function ($sub) {
                $sub->whereNull('deepsky_observation_details.visibility')
                    ->orWhere('deepsky_observation_details.visibility', '!=', 7);
            })
            ->where('observations.observer_username', $this->username)
            ->where('objectnames.catalog', $catalog)
            ->where('observations.has_drawing', 1)
            ->addSelect('objectnames.catindex')->distinct()->get()->count();
    }

    /**
     * Retrieves the count of open cluster observations for the current user.
     *
     * This function selects distinct
     * object names from the 'objects' and 'observations' tables where the object
     * name matches the observation object name, is of type "OPNCL",
     * and belongs to the current user. The count of these distinct object names is
     * returned as the total number of open cluster observations for the current user.
     *
     * @return int The total number of open cluster observations for the current user.
     */
    public function getOpenClusterObservations(): int
    {
        $query = 'select DISTINCT(objects.name) from objects,observations
                                                            where objects.name = observations.target_name
                                                                and objects.type = ? and observations.observer_username = ?';

        return count(DB::select($query, ['OPNCL', $this->username]));
    }

    /**
     * Retrieves the count of open cluster drawings for the current user.
     *
     * This function selects distinct
     * object names from the 'objects' and 'observations' tables where the object
     * name matches the observation object name, has a drawing, is of type "OPNCL",
     * and belongs to the current user. The count of these distinct object
     * names is returned as the total number of open cluster drawings for the current
     * user.
     *
     * @return int The total number of open cluster drawings for the current user.
     */
    public function getOpenClusterDrawings(): int
    {
        $query = 'select DISTINCT(objects.name) from objects,observations
                                                            where objects.name = observations.target_name and observations.has_drawing = 1
                                                                and objects.type = ? and observations.observer_username = ?';

        return count(DB::select($query, ['OPNCL', $this->username]));
    }

    /**
     * Retrieves the count of globular cluster observations for the current user.
     *
     * This function selects distinct
     * object names from the 'objects' and 'observations' tables where the object
     * name matches the observation object name, is of type "GLOCL", and belongs to the
     * current user. The count of these distinct object names is returned as the total
     * number of globular cluster observations for the current user.
     *
     * @return int The total number of globular cluster observations for the current user.
     */
    public function getGlobularClusterObservations(): int
    {
        $query = 'select DISTINCT(objects.name) from objects,observations
                                                            where objects.name = observations.target_name
                                                                and objects.type = ? and observations.observer_username = ?';
        return count(DB::select($query, ['GLOCL', $this->username]));
    }

    /**
     * Retrieves the count of globular cluster drawings for the current user.
     *
     * This function selects distinct
     * object names from the 'objects' and 'observations' tables where the object
     * name matches the observation object name, has a drawing, is of type "GLOCL",
     * and belongs to the current user. The count of these distinct object names is
     * returned as the total number of globular cluster drawings for the current user.
     *
     * @return int The total number of globular cluster drawings for the current user.
     */
    public function getGlobularClusterDrawings(): int
    {
        $query = 'select DISTINCT(objects.name) from objects,observations
                                                            where objects.name = observations.target_name and observations.has_drawing = 1
                                                                and objects.type = ? and observations.observer_username = ?';
        return count(DB::select($query, ['GLOCL', $this->username]));
    }

    /**
     * Retrieves the count of planetary nebula observations for the current user.
     *
     * This function selects distinct
     * object names from the 'objects' and 'observations' tables where the object
     * name matches the observation object name, is of type "PLNNB", and belongs to
     * the current user. The count of these distinct object names is returned as the
     * total number of planetary nebula observations for the current user.
     *
     * @return int The total number of planetary nebula observations for the current user.
     */
    public function getPlanetaryNebulaObservations(): int
    {
        $query = 'select DISTINCT(objects.name) from objects,observations
                                                            where objects.name = observations.target_name
                                                                and objects.type = ? and observations.observer_username = ?';
        return count(DB::select($query, ['PLNNB', $this->username]));
    }

    /**
     * Retrieves the count of planetary nebula drawings for the current user.
     *
     * This function selects distinct
     * object names from the 'objects' and 'observations' tables where the object
     * name matches the observation object name, has a drawing, is of type "PLNNB",
     * and belongs to the current user. The count of these distinct object names is
     * returned as the total number of planetary nebula drawings for the current user.
     *
     * @return int The total number of planetary nebula drawings for the current user.
     */
    public function getPlanetaryNebulaDrawings(): int
    {
        $query = 'select DISTINCT(objects.name) from objects,observations
                                                            where objects.name = observations.target_name and observations.has_drawing = 1
                                                                and objects.type = ? and observations.observer_username = ?';
        return count(DB::select($query, ['PLNNB', $this->username]));
    }

    /**
     * Retrieves the count of galaxy observations for the current user.
     *
     * This function selects distinct
     * object names from the 'objects' and 'observations' tables where the object
     * name matches the observation object name, is of type "GALXY", and belongs to
     * the current user. The count of these distinct object names is returned as
     * the total number of galaxy observations for the current user.
     *
     * @return int The total number of galaxy observations for the current user.
     */
    public function getGalaxyObservations(): int
    {
        $query = 'select DISTINCT(objects.name) from objects,observations
                                                            where objects.name = observations.target_name
                                                                and objects.type = ? and observations.observer_username = ?';
        return count(DB::select($query, ['GALXY', $this->username]));
    }

    /**
     * Retrieves the count of galaxy drawings for the current user.
     *
     * This function selects distinct
     * object names from the 'objects' and 'observations' tables where the object
     * name matches the observation object name, has a drawing, is of type "GALXY",
     * and belongs to the current user. The count of these distinct object names is
     * returned as the total number of galaxy drawings for the current user.
     *
     * @return int The total number of galaxy drawings for the current user.
     */
    public function getGalaxyDrawings(): int
    {
        $query = 'select DISTINCT(objects.name) from objects,observations
                                                            where objects.name = observations.target_name and observations.has_drawing = 1
                                                                and objects.type = ? and observations.observer_username = ?';
        return count(DB::select($query, ['GALXY', $this->username]));
    }

    /**
     * Retrieves the count of nebula observations for the current user.
     *
     * This function selects distinct
     * object names from the 'objects' and 'observations' tables where the object
     * name matches the observation object name and belongs to one of the following
     * object types: "EMINB", "REFNB", "HII", "SNREM" or "WRNEB". The count of these distinct object names is returned as the total
     * number of nebula observations for the current user.
     *
     * @return int The total number of nebula observations for the current user.
     */
    public function getNebulaObservations(): int
    {
        $objectTypes = [
            'EMINB',
            'REFNB',
            'HII',
            'SNREM',
            'WRNEB',
        ];

        $total = 0;

        foreach ($objectTypes as $objectType) {
            $query = 'SELECT DISTINCT(objects.name) FROM objects,observations
                  WHERE objects.name = observations.target_name
                  AND objects.type = ?
                  AND observations.observer_username = ?';
            $results = DB::select($query, [$objectType, $this->username]);
            $total += count($results);
        }

        return $total;
    }

    /**
     * Retrieves the count of nebula drawings for the current user.
     *
     * This function selects distinct
     * object names from the 'objects' and 'observations' tables where the object
     * name matches the observation object name, has a drawing, and belongs to one of
     * the following object types: "EMINB", "REFNB", "HII", "SNREM" or "WRNEB". The count of these distinct object names is returned as
     * the total count of nebula drawings for the current user.
     *
     * @return int The count of nebula drawings for the current user.
     */
    public function getNebulaDrawings(): int
    {
        $objectTypes = [
            'EMINB',
            'REFNB',
            'HII',
            'SNREM',
            'WRNEB',
        ];

        $total = 0;

        foreach ($objectTypes as $objectType) {
            $query = 'SELECT DISTINCT(objects.name) FROM objects,observations
                  WHERE objects.name = observations.target_name
                  AND objects.type = ?
                  AND observations.observer_username = ?
                  AND observations.has_drawing = 1';
            $results = DB::select($query, [$objectType, $this->username]);
            $total += count($results);
        }

        return $total;
    }

    /**
     * Retrieves the count of unique objects with observations made by the user.
     *
     * @return int The count of unique objects with observations.
     */
    public function getUniqueObjectsObservations(): int
    {
        return count(DB::select('select DISTINCT(objects.name) from objects,observations
                                                            where objects.name = observations.target_name
                                                                and observations.observer_username = "' . $this->username . '"'));
    }

    /**
     * Retrieves the count of unique objects with drawings made by the user.
     *
     * @return int The count of unique objects with drawings.
     */
    public function getUniqueObjectsDrawings(): int
    {
        return count(DB::select('select DISTINCT(objects.name) from objects,observations
                                                            where objects.name = observations.target_name and observations.has_drawing = 1
                                                                and observations.observer_username = "' . $this->username . '"'));
    }

    /**
     * Retrieves the count of comet observations made by the user.
     *
     * @return int The count of comet observations.
     */
    public function getCometObservations(): int
    {
        return Observation::where('target_type', 'comet')
            ->where('observer_username', $this->username)
            ->count();
    }

    /**
     * Retrieves the count of comet drawings made by the user.
     *
     * @return int The count of comet drawings.
     */
    public function getCometDrawings(): int
    {
        return Observation::where('target_type', 'comet')
            ->where('observer_username', $this->username)
            ->where('has_drawing', 1)
            ->count();
    }

    /**
     * Retrieves the count of unique comet observations made by the user.
     *
     * @return int The count of unique comet observations.
     */
    public function getUniqueCometObservations(): int
    {
        return Observation::where('target_type', 'comet')
            ->where('observer_username', $this->username)
            ->whereNotNull('target_key')
            ->distinct()
            ->count('target_key');
    }

    /**
     * Retrieves the total number of drawings for the current user.
     *
     * This function counts the rows of the 'observations' table where the
     * 'observer_username' column matches the current user's username and the
     * 'has_drawing' column is 1.
     *
     * @return int The total number of drawings for the current user.
     */
    public function getTotalNumberOfDrawings(): int
    {
        return DB::table('observations')
            ->where('observer_username', $this->username)
            ->where('has_drawing', 1)->get()->count();
    }

    /**
     * Get whether the user is in the top ten of observers (see getRank()).
     *
     * @return bool Whether the user is in the top ten of observers.
     */
    public function isInTopTenOfObservers(): bool
    {
        $rank = $this->getRank();

        return $rank >= 1 && $rank <= 10;
    }

    /**
     * Retrieves the owned observing lists of this user.
     *
     * @return Collection The collection of observing lists owned by this user.
     */
    public function getObservingLists(): Collection
    {
        return $this->observingLists()->get();
    }

    /**
     * Retrieves the public observing lists owned by this user.
     *
     * @return Collection The collection of public observing lists owned by this user.
     */
    public function getPublicObservingLists(): Collection
    {
        return $this->observingLists()->where('public', 1)->get();
    }

    /**
     * Retrieves the count of deep sky observations made by the user in the last year.
     *
     * This method calculates the total number of deep sky observations made by the user in the last year.
     * It queries the 'observations' table for deep sky entries where 'observed_on' lies within the last year
     * and 'observer_user_id' matches the current user's id.
     *
     * The count of these entries is returned, representing the total number of deep sky observations made by the user in the last year.
     *
     * @return int The total number of deep sky observations made by the user in the last year.
     */
    public function getDeepskyObservationsLastYear(): int
    {
        return Observation::where('observed_on', '>=', now()->subYear())->where('observer_user_id', $this->id)->where('target_type', 'deepsky')->count();
    }

    public function getCometObservationsLastYear(): int
    {
        return Observation::where('observed_on', '>=', now()->subYear())->where('observer_user_id', $this->id)->where('target_type', 'comet')->count();
    }

    /**
     * Retrieves the count of deep sky drawings made by the user in the last year.
     *
     * This method calculates the total number of deep sky drawings made by the user in the last year.
     * It queries the 'observations' table for deep sky entries where 'observed_on' lies within the last year,
     * 'observer_user_id' matches the current user's id, and the 'has_drawing' column is set to 1 (indicating that the observation has a drawing).
     *
     * The count of these entries is returned, representing the total number of deep sky drawings made by the user in the last year.
     *
     * @return int The total number of deep sky drawings made by the user in the last year.
     */
    public function getDeepskyDrawingsLastYear(): int
    {
        return Observation::where('observed_on', '>=', now()->subYear())->where('observer_user_id', $this->id)->where('target_type', 'deepsky')->where('has_drawing', 1)->count();
    }

    public function getCometDrawingsLastYear(): int
    {
        return Observation::where('observed_on', '>=', now()->subYear())->where('observer_user_id', $this->id)->where('target_type', 'comet')->where('has_drawing', 1)->count();
    }

    /**
     * The rank of the user among the observers, by number of observations of
     * every kind (deep-sky, comets, planets, Moon and Sun), as on /observers: one more than the number of observers with
     * more observations, so observers with the same number share a rank.
     *
     * @return int The rank, or 0 if the user has no observations.
     */
    public function getRank(): int
    {
        $own = Observation::where('observer_username', $this->username)->count();
        if ($own === 0) {
            return 0;
        }

        return 1 + $this->observersWithMore(self::observationCountsByUsername(), $own);
    }

    /**
     * The rank of the user per category of the observer page (deep-sky,
     * comet, double, sun, moon, planets; see
     * ComputeObserverStats::categoryQueries()), counted as in getRank(),
     * with the number of observers that have a rank in the category. The
     * rank is 0 when the user has no observations in it.
     *
     * @return array<string, array{rank: int, observers: int}>
     */
    public function getCategoryRanks(): array
    {
        $ranks = [];
        foreach (self::categoryObservationCounts() as $category => $counts) {
            $own = $counts[$this->username] ?? 0;
            $ranks[$category] = [
                'rank' => $own > 0 ? 1 + count(array_filter($counts, fn(int $count) => $count > $own)) : 0,
                'observers' => count($counts),
            ];
        }

        return $ranks;
    }

    /**
     * The ranks of getRank() and getCategoryRanks() among the observers of
     * the user's country of residence, under 'all' and the categories. Null
     * when the country is not set or has fewer observers than
     * ObserverCountries::MIN_OBSERVERS.
     *
     * @return array<string, array{rank: int, observers: int}>|null
     */
    public function getCountryRanks(): ?array
    {
        if (!ObserverCountries::isOption($this->country)) {
            return null;
        }

        $compatriots = array_flip(self::query()->where('country', $this->country)->pluck('username')->all());

        $own = Observation::where('observer_username', $this->username)->count();
        $counts = array_intersect_key(self::observationCountsByUsername(), $compatriots);
        $ranks = [
            'all' => [
                'rank' => $own > 0 ? 1 + $this->observersWithMore($counts, $own) : 0,
                'observers' => count($counts),
            ],
        ];

        foreach (self::categoryObservationCounts() as $category => $categoryCounts) {
            $categoryCounts = array_intersect_key($categoryCounts, $compatriots);
            $own = $categoryCounts[$this->username] ?? 0;
            $ranks[$category] = [
                'rank' => $own > 0 ? 1 + count(array_filter($categoryCounts, fn(int $count) => $count > $own)) : 0,
                'observers' => count($categoryCounts),
            ];
        }

        return $ranks;
    }

    /**
     * The number of observations of each observer per category, without the
     * observers that have none, shared by all observer pages: fresh for an
     * hour, for a day after that recomputed after the response.
     *
     * @return array<string, array<string, int>>
     */
    private static function categoryObservationCounts(): array
    {
        return Cache::flexible('observers:category_ranking', [3600, 86400], function () {
            $counts = [];
            foreach (ComputeObserverStats::categoryQueries() as $category => $query) {
                if ($category === 'all') {
                    continue;
                }
                $counts[$category] = $query()
                    ->join('users', 'users.username', '=', 'observations.observer_username')
                    ->groupBy('users.id', 'users.username')
                    ->selectRaw('users.username, COUNT(*) as observations_count')
                    ->pluck('observations_count', 'username')
                    ->map(fn($count) => (int) $count)
                    ->all();
            }

            // As on the observer page, the deep-sky counts leave out the double stars.
            foreach ($counts['double'] as $username => $doubles) {
                $counts['deepsky'][$username] = ($counts['deepsky'][$username] ?? 0) - $doubles;
            }
            $counts['deepsky'] = array_filter($counts['deepsky'], fn(int $count) => $count > 0);

            return $counts;
        });
    }

    /**
     * The number of observers that have a rank (see getRank()).
     */
    public static function rankedObserverCount(): int
    {
        return count(self::observationCountsByUsername());
    }

    /**
     * The number of observations of each observer, shared by the ranks of all
     * observer pages: fresh for an hour, for a day after that counted again
     * after the response, and forgotten when an observation is saved or
     * deleted (Observation::forgetObserverStats()).
     *
     * @return array<array-key, int>
     */
    private static function observationCountsByUsername(): array
    {
        return Cache::flexible(self::OBSERVATION_COUNTS_KEY, [3600, 86400], fn () => self::observationCounts()
            ->selectRaw('COUNT(*) as observations_count')
            ->pluck('observations_count', 'username')
            ->map(fn ($count) => (int) $count)
            ->all());
    }

    /**
     * How many other observers have more than $own observations in $counts,
     * which may hold an older count of the user.
     *
     * @param  array<array-key, int>  $counts
     */
    private function observersWithMore(array $counts, int $own): int
    {
        unset($counts[$this->username]);

        return count(array_filter($counts, fn (int $count) => $count > $own));
    }

    /**
     * The usernames of the observers with a rank of 10 or better (see getRank()).
     *
     * @return array<int, string>
     */
    public static function topTenObserverUsernames(): array
    {
        $counts = self::observationCounts()
            ->addSelect(DB::raw('COUNT(*) as observations_count'))
            ->orderByDesc('observations_count')
            ->get();
        $tenth = $counts->get(9)?->observations_count;

        return $counts
            ->filter(fn($row) => $tenth === null || $row->observations_count >= $tenth)
            ->pluck('username')
            ->map(fn($username) => (string) $username)
            ->values()
            ->all();
    }

    /**
     * The observations grouped per observer, the ranking of /observers.
     */
    private static function observationCounts(): \Illuminate\Database\Query\Builder
    {
        return DB::table('observations')
            ->join('users', 'users.username', '=', 'observations.observer_username')
            ->groupBy('users.id', 'users.username')
            ->select('users.id', 'users.username');
    }

    /**
     * Establishes a relationship between the User model and the Location model.
     *
     * This method defines a one-to-one relationship between the User model and the Location model.
     * The relationship is established based on the 'stdlocation' attribute of the User model and the 'id' attribute of the Location model.
     *
     * @return HasOne The relationship between the User model and the Location model.
     */
    public function standardLocation(): HasOne
    {
        return $this->hasOne(related: Location::class, foreignKey: 'id', localKey: 'stdlocation');
    }

    /**
     * The lens that is always used with the standard telescope (a coma
     * corrector, a Barlow), which the contrast reserve and best
     * magnification are computed with.
     */
    public function standardLensId(): ?int
    {
        if (! $this->stdtelescope) {
            return null;
        }

        $lensId = $this->relationLoaded('standardInstrument')
            ? $this->standardInstrument?->lens_id
            : Instrument::whereKey($this->stdtelescope)->value('lens_id');

        return $lensId ? (int) $lensId : null;
    }

    /**
     * Establishes a relationship between the User model and the Instruments model.
     *
     * This method defines a one-to-one relationship between the User model and the Instruments model.
     * The relationship is established based on the 'stdtelescope' attribute of the User model and the 'id' attribute of the Instruments model.
     *
     * @return HasOne The relationship between the User model and the Instruments model.
     */
    public function standardInstrument(): HasOne
    {
        return $this->hasOne(related: Instrument::class, foreignKey: 'id', localKey: 'stdtelescope');
    }

    public function standardInstrumentSet(): HasOne
    {
        return $this->hasOne(related: \App\Models\InstrumentSet::class, foreignKey: 'id', localKey: 'stdinstrumentset');
    }

    public function observationsCount(): float
    {
        return Observation::getObservationsCountForUserByName($this);
    }

    public function observations(): HasMany
    {
        return $this->hasMany(related: Observation::class, foreignKey: 'observer_username', localKey: 'username');
    }

    /**
     * The browsers in which the observer turned on push notifications.
     */
    public function pushSubscriptions(): HasMany
    {
        return $this->hasMany(PushSubscription::class);
    }

    /**
     * Establishes a relationship between the User model and the Location model.
     *
     * This method defines a one-to-many relationship between the User model and the Location model.
     * The relationship is established based on the 'username' attribute of the User model and the 'observer' attribute of the Location model.
     *
     * @return HasMany The relationship between the User model and the Location model.
     */
    public function locations(): HasMany
    {
        return $this->hasMany(related: Location::class);
    }

    /**
     * Establishes a relationship between the User model and the Instruments model.
     *
     * This method defines a one-to-many relationship between the User model and the Instruments model.
     * The relationship is established based on the 'username' attribute of the User model and the 'observer' attribute of the Instruments model.
     *
     * @return HasMany The relationship between the User model and the Instruments model.
     */
    public function instruments(): HasMany
    {
        return $this->hasMany(related: Instrument::class);
    }

    /**
     * Establishes a relationship between the User model and the Eyepiece model.
     *
     * This method defines a one-to-many relationship between the User model and the Eyepiece model.
     * The relationship is established based on the 'username' attribute of the User model and the 'observer' attribute of the Eyepiece model.
     *
     * @return HasMany The relationship between the User model and the Eyepiece model.
     */
    public function eyepieces(): HasMany
    {
        return $this->hasMany(related: Eyepiece::class)->orderBy('focal_length_mm', 'desc')->orderBy('name');
    }

    /**
     * Establishes a relationship between the User model and the Filters model.
     *
     * This method defines a one-to-many relationship between the User model and the Filters model.
     * The relationship is established based on the 'username' attribute of the User model and the 'observer' attribute of the Filters model.
     *
     * @return HasMany The relationship between the User model and the Filters model.
     */
    public function filters(): HasMany
    {
        return $this->hasMany(related: Filter::class);
    }

    /**
     * Establishes a relationship between the User model and the Lenses model.
     *
     * This method defines a one-to-many relationship between the User model and the Lenses model.
     * The relationship is established based on the 'username' attribute of the User model and the 'observer' attribute of the Lenses model.
     *
     * @return HasMany The relationship between the User model and the Lenses model.
     */
    public function lenses(): HasMany
    {
        return $this->hasMany(related: Lens::class);
    }

    /**
     * Establishes a relationship between the User model and the SketchOfTheWeek model.
     *
     * This method defines a one-to-many relationship between the User model and the SketchOfTheWeek model.
     * The relationship is established based on the 'id' attribute of the User model and the 'user_id' attribute of the SketchOfTheWeek model.
     *
     * @return HasMany The relationship between the User model and the SketchOfTheWeek model.
     */
    public function sketchOfTheWeek(): HasMany
    {
        return $this->hasMany(related: SketchOfTheWeek::class, foreignKey: 'user_id', localKey: 'id');
    }

    /**
     * Establishes a relationship between the User model and the SketchOfTheMonth model.
     *
     * This method defines a one-to-many relationship between the User model and the SketchOfTheMonth model.
     * The relationship is established based on the 'id' attribute of the User model and the 'user_id' attribute of the SketchOfTheMonth model.
     *
     * @return HasMany The relationship between the User model and the SketchOfTheMonth model.
     */
    public function sketchOfTheMonth(): HasMany
    {
        return $this->hasMany(related: SketchOfTheMonth::class, foreignKey: 'user_id', localKey: 'id');
    }

    public function instrumentSets(): HasMany
    {
        return $this->hasMany(related: InstrumentSet::class);
    }

    /**
     * The observer's observing goals.
     */
    public function observingGoals(): HasMany
    {
        return $this->hasMany(ObservingGoal::class);
    }

    /**
     * The observers this user follows.
     */
    public function following(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_follows', 'follower_id', 'followed_id')->withTimestamps();
    }

    /**
     * The observers following this user.
     */
    public function followers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'user_follows', 'followed_id', 'follower_id')->withTimestamps();
    }

    /**
     * The clubs the observer is a member of (an observer can be in several).
     */
    public function clubs(): BelongsToMany
    {
        return $this->belongsToMany(Club::class, 'club_members')
            ->wherePivot('status', ClubMember::MEMBER)
            ->withPivot('role')
            ->withTimestamps();
    }

    public function isFollowing(User $observer): bool
    {
        return UserFollow::where('follower_id', $this->id)->where('followed_id', $observer->id)->exists();
    }

    /**
     * Whether this user may follow the observer: not themselves, and not an
     * observer who blocked them.
     */
    public function canFollow(User $observer): bool
    {
        return (int) $observer->id !== (int) $this->id && !MessageBlock::blocks($observer, $this);
    }

    /**
     * The objects this user follows.
     */
    public function followedObjects(): HasMany
    {
        return $this->hasMany(ObjectFollow::class);
    }

    /**
     * The observations of the observers this user follows and those of
     * others of the objects they follow.
     *
     * @return \Illuminate\Database\Eloquent\Builder<Observation>
     */
    public function followedObservations(): \Illuminate\Database\Eloquent\Builder
    {
        $objects = $this->followedObjects()->get();
        if ($objects->isEmpty()) {
            return $this->followedObserverObservations();
        }

        return Observation::query()->where(fn ($query) => $query
            ->whereIn('observer_username', $this->following()->select('users.username'))
            ->orWhere(fn ($query) => ObjectFollow::constrainObservations($query, $objects)
                ->where('observer_username', '!=', $this->username)));
    }

    /**
     * The observations of the observers this user follows.
     *
     * @return \Illuminate\Database\Eloquent\Builder<Observation>
     */
    public function followedObserverObservations(): \Illuminate\Database\Eloquent\Builder
    {
        return Observation::query()->whereIn('observer_username', $this->following()->select('users.username'));
    }

    /**
     * The observations by others of the objects this user follows.
     *
     * @return \Illuminate\Database\Eloquent\Builder<Observation>
     */
    public function followedObjectObservations(): \Illuminate\Database\Eloquent\Builder
    {
        return ObjectFollow::constrainObservations(Observation::query(), $this->followedObjects()->get())
            ->where('observer_username', '!=', $this->username);
    }

    /**
     * The secret token of the personal RSS feed of the observers and objects
     * this user follows, made the first time it is asked for.
     */
    public function followFeedToken(): string
    {
        if (empty($this->follow_feed_token)) {
            $this->regenerateFollowFeedToken();
        }

        return $this->follow_feed_token;
    }

    /**
     * Give the personal RSS feed a new token, so the old feed URL stops
     * working.
     */
    public function regenerateFollowFeedToken(): void
    {
        $this->forceFill(['follow_feed_token' => Str::random(48)])->save();
    }

    /**
     * The secret token of the personal sky calendar (App\Services\SkyCalendar),
     * made the first time it is asked for.
     */
    public function calendarFeedToken(): string
    {
        if (empty($this->calendar_feed_token)) {
            $this->regenerateCalendarFeedToken();
        }

        return $this->calendar_feed_token;
    }

    /**
     * Give the sky calendar a new token, so the old calendar URL stops
     * working.
     */
    public function regenerateCalendarFeedToken(): void
    {
        $this->forceFill(['calendar_feed_token' => Str::random(48)])->save();
    }

    /**
     * Get the observing lists owned by this user.
     */
    public function observingLists(): HasMany
    {
        return $this->hasMany(related: ObservingList::class, foreignKey: 'owner_user_id', localKey: 'id');
    }

    /**
     * Get the active observing list for this user.
     */
    public function activeObservingList(): HasOne
    {
        return $this->hasOne(related: ObservingList::class, foreignKey: 'id', localKey: 'active_observing_list_id');
    }

    /**
     * Get the observing lists subscribed to by this user.
     */
    public function subscribedObservingLists()
    {
        return $this->belongsToMany(
            ObservingList::class,
            'observing_list_subscriptions',
            'user_id',
            'observing_list_id'
        )->withTimestamps();
    }

    /**
     * The observing lists this user is working on ("Working on", ObservingListPin).
     */
    public function pinnedObservingLists()
    {
        return $this->belongsToMany(
            ObservingList::class,
            'observing_list_pins',
            'user_id',
            'observing_list_id'
        )->withTimestamps();
    }

    /**
     * Get all observing lists accessible to this user (owned + subscribed).
     */
    public function getAccessibleObservingLists()
    {
        return $this->observingLists()->union(
            $this->subscribedObservingLists()
        )->orderBy('created_at', 'desc');
    }

    /**
     * Register model event hooks to react when the user's standard instrument,
     * location or lens changes. We enqueue a background job to recompute
     * contrast-reserve metrics for the user so the cached per-user metrics stay
     * in sync with profile changes.
     */
    protected static function booted()
    {
        static::updated(function (self $user) {
            try {
                // Field names used in the database: stdtelescope (instrument) and stdlocation
                // The metrics are stored per lens as well: the lens of the standard
                // telescope (Instrument recomputes them when that lens changes)
                if ($user->wasChanged(['stdtelescope', 'stdlocation'])) {
                    $instrId = $user->stdtelescope ?? null;
                    $locId = $user->stdlocation ?? null;
                    $lensId = $user->standardLensId();
                    Log::info('User: standard instrument/location changed - enqueuing metrics recompute', ['user_id' => $user->id, 'stdtelescope' => $instrId, 'stdlocation' => $locId, 'lens' => $lensId]);

                    // Enqueue the job so it runs asynchronously (and itself will dispatch per-object jobs)
                    EnqueueComputeCRForUser::dispatch($user->id, $instrId, $locId, $lensId);
                }
            } catch (\Throwable $ex) {
                Log::error('User: failed to enqueue metrics recompute', ['error' => $ex->getMessage(), 'user_id' => $user->id]);
            }
        });
    }
}
