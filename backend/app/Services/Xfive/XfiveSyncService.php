<?php

namespace App\Services\Xfive;

use App\Models\SyncRun;
use App\Models\Team;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Orchestra l'aggiornamento da XFive.
 *   scope "current": stagione in corso (calendario provvisorio, risultati);
 *   scope "history": stagioni passate del club (storico).
 */
final class XfiveSyncService
{
    public function __construct(
        private readonly XfiveClient $client,
        private readonly PrintableCalendarParser $calendar,
        private readonly ClubHistoryParser $history,
        private readonly CompetitionSyncer $syncer,
        private readonly CalendarListParser $cupCalendar,
    ) {}

    /** $existing: un SyncRun già creato (es. dalla richiesta HTTP) da portare a termine. */
    public function run(string $scope, ?SyncRun $existing = null): SyncRun
    {
        $run = $existing ?? SyncRun::create([
            'scope' => $scope,
            'status' => 'running',
            'started_at' => now(),
            'stats' => [],
        ]);

        $stats = ['competitions' => 0, 'fixtures' => 0, 'created' => 0, 'updated' => 0, 'cancelled' => 0, 'errors' => 0];
        $error = null;

        try {
            $currentLabel = (string) config('amir.xfive.current_season');

            foreach ((array) config('amir.xfive.seasons') as $sid => $label) {
                $isCurrent = $label === $currentLabel;
                if (($scope === 'current') !== $isCurrent) {
                    continue;
                }

                foreach ($this->tournamentsFor((int) $sid, (string) $label, $isCurrent) as $tournament) {
                    try {
                        $fixtures = $this->calendar->parse($this->client->printableCalendar($tournament['id']))
                            ?: $this->cupFixtures($tournament['id']);
                        $result = $this->syncer->sync($tournament, $fixtures, $isCurrent);

                        $stats['competitions']++;
                        foreach (['fixtures', 'created', 'updated', 'cancelled'] as $key) {
                            $stats[$key] += $result[$key];
                        }
                    } catch (Throwable $e) {
                        $stats['errors']++;
                        $error = "Torneo {$tournament['id']}: ".$e->getMessage();
                        Log::warning('Sync XFive: '.$error);
                    }
                }
            }

            $status = ($stats['errors'] > 0 && $stats['competitions'] === 0) ? 'error' : 'ok';
        } catch (Throwable $e) {
            $status = 'error';
            $error = $e->getMessage();
            Log::error('Sync XFive fallita: '.$error);
        }

        $run->update([
            'status' => $status,
            'finished_at' => now(),
            'stats' => $stats,
            'error' => $error,
        ]);

        return $run->refresh();
    }

    /**
     * Le NOSTRE partite di una coppa a tabellone: il suo calendario stampabile è un disegno senza partite, l'elenco
     * della pagina «Calendario» sì ma non ha gli id dei club. Il tabellone intero sta nella Mixed Zone. Le partite con
     * un'avversaria ancora da decidere («Vincente Ottavo 1») si saltano: arrivano quando XFive scrive il nome.
     *
     * @return array<int, array<string, mixed>>
     */
    private function cupFixtures(int $tournamentId): array
    {
        $html = $this->client->calendarList($tournamentId);
        if (trim($html) === '') {
            return [];
        }

        $own = (int) config('amir.own.club_id');
        $fixtures = [];
        foreach ($this->cupCalendar->parse($html, $tournamentId) as $f) {
            foreach (['home', 'away'] as $side) {
                $f[$side]['club_id'] = $this->clubId($f[$side]);
            }
            if ($f['home']['club_id'] && $f['away']['club_id'] && in_array($own, [$f['home']['club_id'], $f['away']['club_id']], true)) {
                $fixtures[] = $f;
            }
        }

        return $fixtures;
    }

    /**
     * L'id del club: il file dello stemma si chiama «{id}{15 caratteri a caso}.png»; senza stemma vale il nome.
     *
     * @param  array{name:string,badge_url:?string}  $side
     */
    private function clubId(array $side): ?int
    {
        if (preg_match('~/badge/\w+/(\d+)[0-9A-Za-z]{15}\.\w+$~', (string) $side['badge_url'], $m)) {
            return (int) $m[1];
        }
        $id = Team::where('name', $side['name'])->value('xfive_club_id');

        return $id ? (int) $id : null;
    }

    /**
     * Tornei disputati dal nostro club in una stagione. Per quella corrente si
     * aggiungono anche quelli indicati in configurazione.
     *
     * @return array<int, array{id:int,slug:string,name:string,format:int,url:?string,season:string,own:bool}>
     */
    private function tournamentsFor(int $seasonId, string $season, bool $isCurrent): array
    {
        $html = $this->client->clubSeasonTournaments((int) config('amir.own.club_id'), $seasonId);

        $list = array_map(
            fn (array $t) => $t + ['season' => $season, 'own' => true],
            $this->history->parse($html),
        );

        if ($isCurrent) {
            $known = array_column($list, 'id');
            foreach ((array) config('amir.xfive.current_tournaments') as $id) {
                if (! in_array((int) $id, $known, true)) {
                    $list[] = [
                        'id' => (int) $id,
                        'slug' => '',
                        'name' => "Torneo {$id}",
                        'format' => (int) config('amir.own.format'),
                        'url' => null,
                        'season' => $season,
                        'own' => false,
                    ];
                }
            }
        }

        return $list;
    }
}
