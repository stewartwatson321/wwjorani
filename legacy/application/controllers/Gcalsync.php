<?php
defined('BASEPATH') OR exit('No direct script access allowed');

/**
 * Keeps a Google Calendar in step with Jorani's accepted leave.
 *
 * Command line only:
 *   php index.php gcalsync run        one pass: compare Jorani with Google and fix the differences
 *   php index.php gcalsync plan       the same comparison, but only prints what it would change
 *
 * Run every minute (see the "gcalsync" service in the deployment's compose.yaml), so a leave that
 * is accepted, edited, cancelled or deleted appears in Google within about a minute, whichever
 * screen, API call or HR edit changed it. Because every pass compares against Google itself, the
 * calendar also heals itself after an outage or a manual change.
 *
 * Settings (environment):
 *   GCAL_ENABLED            true to allow "run" to change Google (default false)
 *   GCAL_CALENDAR_ID        the Google calendar id
 *   GCAL_CREDENTIALS_FILE   service account key file (JSON), shared on that calendar
 *   GCAL_ENTITY             organisation entity id (default 0 = root), GCAL_INCLUDE_CHILDREN (default true)
 *   GCAL_STATUSES           leave statuses to show (default "3,5": accepted, and accepted with a
 *                           cancellation pending - still a valid leave until the cancellation is accepted)
 *   GCAL_TIMEZONE           default Europe/London
 *   GCAL_MORNING            half-day morning block, default 09:00-13:00
 *   GCAL_AFTERNOON          half-day afternoon block, default 13:00-17:30
 *   GCAL_ID_HOST            host name used in the event ids (default the server's name). Keep it
 *                           fixed: changing it would give every leave a new Google event.
 *   GCAL_ADOPT_HEX_IDS      true (default): also manage events whose id is 32 hex characters with no
 *                           Jorani marker - the ones the old ics-gcal-sync container created
 *   GCAL_MAX_DELETE         refuse a pass that would delete more than this many events (default 25)
 *                           unless GCAL_ALLOW_MASS_DELETE=true; protects against a bad query
 *                           emptying the calendar
 */
class Gcalsync extends CI_Controller
{
    public function __construct()
    {
        parent::__construct();
        if (!is_cli()) {
            show_error('This script can only be accessed via the command line', 403);
            exit;
        }
    }

    public function run(): void
    {
        $this->sync(self::envBool('GCAL_ENABLED', false) === false);
    }

    public function plan(): void
    {
        $this->sync(true);
    }

    private static function env(string $name, string $default = ''): string
    {
        $v = getenv($name);
        return ($v === false || $v === '') ? $default : $v;
    }

    private static function envBool(string $name, bool $default): bool
    {
        $v = getenv($name);
        return ($v === false || $v === '') ? $default : filter_var($v, FILTER_VALIDATE_BOOLEAN);
    }

    /** Same UUIDv5 as Ics::generate_uuidv5, so ids match the ICS feed's UIDs. */
    public static function uuidv5(string $string): string
    {
        $nstr = pack('H*', str_replace(['{', '}', '-'], '', '4e2962e0-6125-4d6a-b9c3-4b7918113733'));
        $hash = sha1($nstr . $string);
        // Format string kept exactly as Ics.php (including %04s on the two integers) so ids match the
        // events the old sync created.
        return sprintf('%08s-%04s-%04s-%04s-%12s',
            substr($hash, 0, 8), substr($hash, 8, 4),
            (hexdec(substr($hash, 12, 4)) & 0x0fff) | 0x5000,
            (hexdec(substr($hash, 16, 4)) & 0x3fff) | 0x8000,
            substr($hash, 20, 12));
    }

    /** Google event id for a leave: md5 of the feed UID, as the old ics-gcal-sync used. */
    public static function eventId(int $leaveId, string $host): string
    {
        return md5(self::uuidv5('jorani-leave-' . $leaveId . '@' . $host));
    }

    /**
     * Google event for one leave row (as returned by leaves_model->entity()).
     * Full days (starting in the morning and ending in the afternoon) become all-day events;
     * anything involving a half day becomes a timed block.
     */
    public static function buildEvent(array $row, string $host, string $tz, array $morning, array $afternoon): array
    {
        $summary = trim($row['firstname'] . ' ' . $row['lastname']);
        $cause = trim((string)($row['cause'] ?? ''));
        $description = $row['type'] . ($cause !== '' ? ' / ' . $cause : '');
        $sd = substr($row['startdate'], 0, 10);
        $ed = substr($row['enddate'], 0, 10);
        if ($row['startdatetype'] === 'Morning' && $row['enddatetype'] === 'Afternoon') {
            $endExclusive = (new DateTime($ed))->modify('+1 day')->format('Y-m-d');
            $start = ['date' => $sd];
            $end = ['date' => $endExclusive];
        } else {
            $from = $row['startdatetype'] === 'Morning' ? $morning[0] : $afternoon[0];
            $to = $row['enddatetype'] === 'Morning' ? $morning[1] : $afternoon[1];
            $start = ['dateTime' => $sd . 'T' . $from . ':00', 'timeZone' => $tz];
            $end = ['dateTime' => $ed . 'T' . $to . ':00', 'timeZone' => $tz];
        }
        $content = ['summary' => $summary, 'description' => $description, 'start' => $start, 'end' => $end];
        $event = $content + [
            'id' => self::eventId((int)$row['id'], $host),
            'status' => 'confirmed',
            'extendedProperties' => ['private' => [
                'jorani_leave' => (string)$row['id'],
                'jorani_hash' => sha1(json_encode($content)),
            ]],
        ];
        return $event;
    }

    /** Is this Google event one we look after? */
    public static function isManaged(array $item, bool $adoptHexIds): bool
    {
        if (isset($item['extendedProperties']['private']['jorani_leave'])) {
            return true;
        }
        return $adoptHexIds && preg_match('/^[0-9a-f]{32}$/', $item['id']) === 1;
    }

    private static function parseBlock(string $value, string $default): array
    {
        $v = preg_match('/^\d{2}:\d{2}-\d{2}:\d{2}$/', $value) ? $value : $default;
        return explode('-', $v);
    }

    private function sync(bool $dryRun): void
    {
        $started = microtime(true);
        $calendarId = self::env('GCAL_CALENDAR_ID');
        $keyFile = self::env('GCAL_CREDENTIALS_FILE');
        if ($calendarId === '' || $keyFile === '') {
            echo "gcalsync: GCAL_CALENDAR_ID and GCAL_CREDENTIALS_FILE must be set - nothing done\n";
            return;
        }
        $tz = self::env('GCAL_TIMEZONE', 'Europe/London');
        $morning = self::parseBlock(self::env('GCAL_MORNING'), '09:00-13:00');
        $afternoon = self::parseBlock(self::env('GCAL_AFTERNOON'), '13:00-17:30');
        $host = self::env('GCAL_ID_HOST', $_SERVER['SERVER_NAME'] ?? 'jorani.local');
        $entity = (int)self::env('GCAL_ENTITY', '0');
        $children = self::envBool('GCAL_INCLUDE_CHILDREN', true);
        $statuses = array_map('intval', explode(',', self::env('GCAL_STATUSES', LMS_ACCEPTED . ',' . LMS_CANCELLATION)));
        $adopt = self::envBool('GCAL_ADOPT_HEX_IDS', true);
        $maxDelete = (int)self::env('GCAL_MAX_DELETE', '25');
        $allowMass = self::envBool('GCAL_ALLOW_MASS_DELETE', false);

        try {
            // 1. What Jorani says should be in the calendar
            $this->load->model('leaves_model');
            $rows = $this->leaves_model->entity($entity, $children);
            $wanted = [];
            foreach ($rows as $row) {
                if (in_array((int)$row['status'], $statuses, true)) {
                    $event = self::buildEvent($row, $host, $tz, $morning, $afternoon);
                    $wanted[$event['id']] = $event;
                }
            }

            // 2. What Google has
            $this->load->library('gcal_api', ['key_file' => $keyFile, 'calendar_id' => $calendarId]);
            $existing = $this->gcal_api->listEvents();

            // 3. Differences
            $toCreate = $toUpdate = $toDelete = [];
            foreach ($wanted as $id => $event) {
                if (!isset($existing[$id])) {
                    $toCreate[$id] = $event;
                } elseif (($existing[$id]['extendedProperties']['private']['jorani_hash'] ?? '')
                    !== $event['extendedProperties']['private']['jorani_hash']) {
                    $toUpdate[$id] = $event;
                }
            }
            foreach ($existing as $id => $item) {
                if (!isset($wanted[$id]) && self::isManaged($item, $adopt)) {
                    $toDelete[$id] = $item;
                }
            }

            $nothingToDo = !$toCreate && !$toUpdate && !$toDelete;
            if ($nothingToDo && !$dryRun) {
                return;   // in step: stay quiet, so the log only shows passes that changed something
            }
            $mode = $dryRun ? 'PLAN (no changes made)' : 'run';
            printf("[%s] gcalsync %s: %d accepted leaves, %d events in Google -> create %d, update %d, delete %d\n",
                date('Y-m-d H:i:s'), $mode, count($wanted), count($existing),
                count($toCreate), count($toUpdate), count($toDelete));

            if (count($wanted) === 0) {
                echo "gcalsync: Jorani returned no leave at all - refusing to touch Google (check GCAL_ENTITY / database)\n";
                return;
            }
            if (count($toDelete) > $maxDelete && !$allowMass) {
                echo "gcalsync: would delete " . count($toDelete) . " events (limit $maxDelete) - stopped. "
                    . "Check with 'plan'; if correct, run once with GCAL_ALLOW_MASS_DELETE=true\n";
                $dryRun = true;
            }

            if ($dryRun) {
                $show = 15;
                foreach (['+' => $toCreate, '~' => $toUpdate] as $sign => $list) {
                    foreach (array_slice($list, 0, $show) as $e) {
                        $when = $e['start']['date'] ?? $e['start']['dateTime'];
                        echo "  $sign {$e['summary']}  $when  ({$e['description']})\n";
                    }
                    if (count($list) > $show) {
                        echo "  $sign ... and " . (count($list) - $show) . " more\n";
                    }
                }
                foreach (array_slice($toDelete, 0, $show) as $id => $e) {
                    echo "  - " . ($e['summary'] ?? '(no title)') . "  [$id]\n";
                }
                if (count($toDelete) > $show) {
                    echo "  - ... and " . (count($toDelete) - $show) . " more\n";
                }
                return;
            }

            // 4. Apply. One failure does not stop the rest; the next pass retries it.
            $failed = 0;
            foreach ($toCreate as $event) {
                try { $this->gcal_api->create($event); } catch (Throwable $e) { $failed++; echo '  ! ' . $e->getMessage() . "\n"; }
            }
            foreach ($toUpdate as $id => $event) {
                try { $this->gcal_api->replace($id, $event); } catch (Throwable $e) { $failed++; echo '  ! ' . $e->getMessage() . "\n"; }
            }
            foreach (array_keys($toDelete) as $id) {
                try { $this->gcal_api->delete($id); } catch (Throwable $e) { $failed++; echo '  ! ' . $e->getMessage() . "\n"; }
            }
            if ($toCreate || $toUpdate || $toDelete || $failed) {
                printf("[%s] gcalsync done: %d failed, %d API calls, %.1fs\n",
                    date('Y-m-d H:i:s'), $failed, $this->gcal_api->calls, microtime(true) - $started);
            }
        } catch (Throwable $e) {
            echo '[' . date('Y-m-d H:i:s') . '] gcalsync ERROR: ' . $e->getMessage() . "\n";
        }
    }
}
