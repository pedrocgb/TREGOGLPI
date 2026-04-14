<?php

/**
 * -------------------------------------------------------------------------
 * slareporttrego plugin for GLPI
 * -------------------------------------------------------------------------
 *
 * MIT License
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 * -------------------------------------------------------------------------
 */

class PluginSlareporttregoAssignStageTracker
{
    private const TABLE = 'glpi_plugin_slareporttrego_ticket_assign_stages';
    private const GROUP_CALENDAR_TABLE = 'glpi_plugin_slareporttrego_group_calendars';
    private const ASSIGNED_SLA_SECONDS = 3600;
    private const LOG_OPTION_TECH_ASSIGN = 5;
    private const LOG_OPTION_GROUP_ASSIGN = 8;

    public static function install(): void
    {
        self::createStageTableIfMissing();
        self::migrateStageTable();
        self::createGroupCalendarTableIfMissing();

        if (!self::hasRows()) {
            self::backfillFromLogs();
            self::seedCurrentOpenStages();
        }
    }

    public static function uninstall(): void
    {
        global $DB;

        if ($DB->tableExists(self::TABLE)) {
            $DB->doQueryOrDie(
                "DROP TABLE IF EXISTS `" . self::TABLE . "`",
                'Drop SLA report trego ticket assignment stages table'
            );
        }

        if ($DB->tableExists(self::GROUP_CALENDAR_TABLE)) {
            $DB->doQueryOrDie(
                "DROP TABLE IF EXISTS `" . self::GROUP_CALENDAR_TABLE . "`",
                'Drop SLA report trego group calendars table'
            );
        }
    }

    public static function handleItemAdd(CommonDBTM $item): void
    {
        if (!self::stageTableExists()) {
            return;
        }

        $itemtype = get_class($item);
        if ($itemtype === 'Group_Ticket') {
            self::handleGroupTicketAdd($item);
            return;
        }

        if ($itemtype === 'Ticket_User') {
            self::handleTicketUserAdd($item);
        }
    }

    public static function getAvailableGroups(): array
    {
        global $DB;

        $groups = [];
        $iterator = $DB->request([
            'SELECT' => ['id', 'name', 'completename'],
            'FROM'   => 'glpi_groups',
            'WHERE'  => ['is_assign' => 1],
            'ORDER'  => ['completename ASC', 'name ASC'],
        ]);

        foreach ($iterator as $row) {
            $group_id = (int) ($row['id'] ?? 0);
            if ($group_id <= 0) {
                continue;
            }

            $group_name = trim((string) ($row['completename'] ?? ''));
            if ($group_name === '') {
                $group_name = trim((string) ($row['name'] ?? ''));
            }
            if ($group_name === '') {
                $group_name = 'Grupo #' . $group_id;
            }

            $groups[] = [
                'id'   => $group_id,
                'name' => $group_name,
            ];
        }

        return $groups;
    }

    public static function getAvailableCalendars(): array
    {
        global $DB;

        $calendars = [];
        $iterator = $DB->request([
            'SELECT' => ['id', 'name'],
            'FROM'   => 'glpi_calendars',
            'ORDER'  => ['name ASC', 'id ASC'],
        ]);

        foreach ($iterator as $row) {
            $calendar_id = (int) ($row['id'] ?? 0);
            if ($calendar_id <= 0) {
                continue;
            }

            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                $name = 'Calendário #' . $calendar_id;
            }

            $calendars[] = [
                'id'   => $calendar_id,
                'name' => $name,
            ];
        }

        return $calendars;
    }

    public static function getGroupCalendarMappings(): array
    {
        global $DB;

        if (!$DB->tableExists(self::GROUP_CALENDAR_TABLE)) {
            return [];
        }

        $mappings = [];
        $iterator = $DB->request([
            'SELECT' => ['groups_id', 'calendars_id'],
            'FROM'   => self::GROUP_CALENDAR_TABLE,
        ]);

        foreach ($iterator as $row) {
            $group_id = (int) ($row['groups_id'] ?? 0);
            $calendar_id = (int) ($row['calendars_id'] ?? 0);
            if ($group_id <= 0 || $calendar_id <= 0) {
                continue;
            }

            $mappings[] = [
                'groups_id'     => $group_id,
                'group_name'    => self::getGroupName($group_id),
                'calendars_id'  => $calendar_id,
                'calendar_name' => self::getCalendarName($calendar_id),
            ];
        }

        usort(
            $mappings,
            static fn(array $a, array $b): int => strcmp($a['group_name'], $b['group_name'])
        );

        return $mappings;
    }

    public static function getGroupCalendarId(int $group_id): int
    {
        global $DB;

        if ($group_id <= 0 || !$DB->tableExists(self::GROUP_CALENDAR_TABLE)) {
            return 0;
        }

        $iterator = $DB->request([
            'SELECT' => ['calendars_id'],
            'FROM'   => self::GROUP_CALENDAR_TABLE,
            'WHERE'  => ['groups_id' => $group_id],
            'LIMIT'  => 1,
        ]);

        if (count($iterator) === 0) {
            return 0;
        }

        $row = $iterator->current();
        return (int) ($row['calendars_id'] ?? 0);
    }

    public static function saveGroupCalendar(int $group_id, int $calendar_id): bool
    {
        global $DB;

        if ($group_id <= 0 || !self::groupExists($group_id)) {
            return false;
        }

        self::createGroupCalendarTableIfMissing();

        if ($calendar_id <= 0) {
            $DB->delete(self::GROUP_CALENDAR_TABLE, ['groups_id' => $group_id]);
            return true;
        }

        if (!self::calendarExists($calendar_id)) {
            return false;
        }

        return (bool) $DB->updateOrInsert(
            self::GROUP_CALENDAR_TABLE,
            ['calendars_id' => $calendar_id],
            ['groups_id'    => $group_id]
        );
    }

    public static function getReportRows(int $group_id, string $date_from_start, string $date_to_end): array
    {
        global $DB;

        if ($group_id <= 0 || !self::stageTableExists()) {
            return [];
        }

        $sql = "SELECT *
                FROM `" . self::TABLE . "`
                WHERE `groups_id` = " . (int) $group_id . "
                  AND `stage_started_at` >= '" . $DB->escape($date_from_start) . "'
                  AND `stage_started_at` <= '" . $DB->escape($date_to_end) . "'
                ORDER BY `stage_started_at` ASC, `id` ASC";

        $rows = [];
        $iterator = $DB->request($sql);
        foreach ($iterator as $row) {
            $rows[] = $row;
        }

        return $rows;
    }

    public static function getGroupDisplayName(int $group_id): string
    {
        return self::getGroupName($group_id);
    }

    public static function getCalendarDisplayName(int $calendar_id): string
    {
        return self::getCalendarName($calendar_id);
    }

    private static function handleGroupTicketAdd(CommonDBTM $item): void
    {
        $actor_type = (int) ($item->fields['type'] ?? 0);
        if ($actor_type !== CommonITILActor::ASSIGN) {
            return;
        }

        $ticket_id = (int) ($item->fields['tickets_id'] ?? 0);
        $group_id = (int) ($item->fields['groups_id'] ?? 0);
        if ($ticket_id <= 0 || $group_id <= 0) {
            return;
        }

        $event_at = self::getCurrentDatetime();
        self::registerGroupAssignment($ticket_id, $group_id, $event_at, false);
        self::resetTicketAssignmentClock($ticket_id, $group_id, $event_at);
    }

    private static function handleTicketUserAdd(CommonDBTM $item): void
    {
        $actor_type = (int) ($item->fields['type'] ?? 0);
        if ($actor_type !== CommonITILActor::ASSIGN) {
            return;
        }

        $ticket_id = (int) ($item->fields['tickets_id'] ?? 0);
        $user_id = (int) ($item->fields['users_id'] ?? 0);
        if ($ticket_id <= 0 || $user_id <= 0) {
            return;
        }

        self::registerTechnicianAssignment($ticket_id, $user_id, self::getCurrentDatetime(), false);
    }

    private static function createStageTableIfMissing(): void
    {
        global $DB;

        $create_sql = "CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `tickets_id` int unsigned NOT NULL DEFAULT 0,
            `entities_id` int unsigned NOT NULL DEFAULT 0,
            `ticket_name` varchar(255) NOT NULL DEFAULT '',
            `ticket_date` timestamp NULL DEFAULT NULL,
            `requester_names` text DEFAULT NULL,
            `groups_id` int unsigned NOT NULL DEFAULT 0,
            `group_name` varchar(255) NOT NULL DEFAULT '',
            `calendars_id` int unsigned NOT NULL DEFAULT 0,
            `users_id_assign` int unsigned NOT NULL DEFAULT 0,
            `technician_name` varchar(255) NOT NULL DEFAULT '',
            `stage_started_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `stage_deadline_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `first_assigned_at` timestamp NULL DEFAULT NULL,
            `assignment_delay_seconds` int unsigned DEFAULT NULL,
            `assignment_delay_minutes` decimal(10,2) DEFAULT NULL,
            `assigned_on_time` tinyint(1) DEFAULT NULL,
            `is_open` tinyint(1) NOT NULL DEFAULT 1,
            `close_reason` varchar(64) NOT NULL DEFAULT 'awaiting_assignment',
            `date_creation` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
            `date_mod` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_ticket_open` (`tickets_id`, `is_open`, `stage_started_at`),
            KEY `idx_group_started` (`groups_id`, `stage_started_at`),
            KEY `idx_calendar` (`calendars_id`),
            KEY `idx_user_assigned` (`users_id_assign`, `first_assigned_at`),
            KEY `idx_assigned_on_time` (`assigned_on_time`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

        $DB->doQueryOrDie($create_sql, 'Create SLA report trego ticket assignment stages table');
    }

    private static function migrateStageTable(): void
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE)) {
            return;
        }

        if (!$DB->fieldExists(self::TABLE, 'calendars_id')) {
            $DB->doQueryOrDie(
                "ALTER TABLE `" . self::TABLE . "` 
                 ADD COLUMN `calendars_id` int unsigned NOT NULL DEFAULT 0 AFTER `group_name`",
                'Add calendars_id column in SLA report trego ticket assignment stages table'
            );
        }
    }

    private static function createGroupCalendarTableIfMissing(): void
    {
        global $DB;

        $create_sql = "CREATE TABLE IF NOT EXISTS `" . self::GROUP_CALENDAR_TABLE . "` (
            `id` int unsigned NOT NULL AUTO_INCREMENT,
            `groups_id` int unsigned NOT NULL,
            `calendars_id` int unsigned NOT NULL,
            `date_creation` timestamp NULL DEFAULT CURRENT_TIMESTAMP,
            `date_mod` timestamp NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_group` (`groups_id`),
            KEY `idx_calendar` (`calendars_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

        $DB->doQueryOrDie($create_sql, 'Create SLA report trego group calendars table');
    }

    private static function stageTableExists(): bool
    {
        global $DB;

        return $DB->tableExists(self::TABLE);
    }

    private static function hasRows(): bool
    {
        global $DB;

        if (!$DB->tableExists(self::TABLE)) {
            return false;
        }

        $iterator = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => self::TABLE,
            'LIMIT'  => 1,
        ]);

        return count($iterator) > 0;
    }

    private static function backfillFromLogs(): void
    {
        global $DB;

        if (!$DB->tableExists('glpi_logs')) {
            return;
        }

        $iterator = $DB->request([
            'SELECT' => ['id_search_option', 'items_id', 'new_value', 'date_mod'],
            'FROM'   => 'glpi_logs',
            'WHERE'  => [
                'itemtype'         => 'Ticket',
                'id_search_option' => [self::LOG_OPTION_TECH_ASSIGN, self::LOG_OPTION_GROUP_ASSIGN],
            ],
            'ORDER'  => ['items_id ASC', 'date_mod ASC', 'id ASC'],
        ]);

        foreach ($iterator as $row) {
            $ticket_id = (int) ($row['items_id'] ?? 0);
            if ($ticket_id <= 0) {
                continue;
            }

            $new_value = trim((string) ($row['new_value'] ?? ''));
            if ($new_value === '') {
                continue;
            }

            $actor_id = self::extractActorIdFromLogValue($new_value);
            if ($actor_id <= 0) {
                continue;
            }

            $event_at = self::normalizeDatetime((string) ($row['date_mod'] ?? ''));
            if ((int) $row['id_search_option'] === self::LOG_OPTION_GROUP_ASSIGN) {
                self::registerGroupAssignment($ticket_id, $actor_id, $event_at, true);
                continue;
            }

            if ((int) $row['id_search_option'] === self::LOG_OPTION_TECH_ASSIGN) {
                self::registerTechnicianAssignment($ticket_id, $actor_id, $event_at, true);
            }
        }
    }

    private static function seedCurrentOpenStages(): void
    {
        global $DB;

        if (!$DB->tableExists('glpi_groups_tickets') || !$DB->tableExists('glpi_tickets_users')) {
            return;
        }

        $latest_group_by_ticket = [];
        $groups_iterator = $DB->request([
            'SELECT' => ['tickets_id', 'groups_id'],
            'FROM'   => 'glpi_groups_tickets',
            'WHERE'  => ['type' => CommonITILActor::ASSIGN],
            'ORDER'  => 'id ASC',
        ]);

        foreach ($groups_iterator as $row) {
            $ticket_id = (int) ($row['tickets_id'] ?? 0);
            $group_id = (int) ($row['groups_id'] ?? 0);
            if ($ticket_id > 0 && $group_id > 0) {
                $latest_group_by_ticket[$ticket_id] = $group_id;
            }
        }

        $now = self::getCurrentDatetime();
        foreach ($latest_group_by_ticket as $ticket_id => $group_id) {
            if (self::getOpenStage($ticket_id) !== null) {
                continue;
            }

            if (self::hasAssignedTechnician($ticket_id)) {
                continue;
            }

            self::createStage($ticket_id, $group_id, $now);
        }
    }

    private static function hasAssignedTechnician(int $ticket_id): bool
    {
        global $DB;

        $iterator = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_tickets_users',
            'WHERE'  => [
                'tickets_id' => $ticket_id,
                'type'       => CommonITILActor::ASSIGN,
            ],
            'LIMIT'  => 1,
        ]);

        return count($iterator) > 0;
    }

    private static function registerGroupAssignment(
        int $ticket_id,
        int $group_id,
        string $event_at,
        bool $from_backfill
    ): void {
        $open_stage = self::getOpenStage($ticket_id);
        if ($open_stage !== null) {
            $open_group_id = (int) ($open_stage['groups_id'] ?? 0);
            if ($open_group_id === $group_id) {
                return;
            }

            self::closeStageWithoutAssignment((int) $open_stage['id'], 'escalated_without_assign');
        }

        self::createStage($ticket_id, $group_id, $event_at);

        if (!$from_backfill) {
            self::refreshOpenStageMetadata($ticket_id);
        }
    }

    private static function registerTechnicianAssignment(
        int $ticket_id,
        int $user_id,
        string $event_at,
        bool $from_backfill
    ): void {
        global $DB;

        $open_stage = self::getOpenStage($ticket_id);
        if ($open_stage === null) {
            $fallback_group_id = self::getCurrentAssignedGroupId($ticket_id);
            if ($fallback_group_id <= 0) {
                return;
            }

            $stage_id = self::createStage($ticket_id, $fallback_group_id, $event_at);
            if ($stage_id <= 0) {
                return;
            }

            $open_stage = self::getStageById($stage_id);
            if ($open_stage === null) {
                return;
            }
        }

        $stage_id = (int) ($open_stage['id'] ?? 0);
        if ($stage_id <= 0 || !empty($open_stage['first_assigned_at'])) {
            return;
        }

        $calendar_id = (int) ($open_stage['calendars_id'] ?? 0);
        if ($calendar_id <= 0) {
            $calendar_id = self::resolveCalendarForGroup(
                (int) ($open_stage['groups_id'] ?? 0),
                (int) ($open_stage['entities_id'] ?? 0)
            );
        }

        $delay_seconds = self::computeWorkingDelaySeconds(
            (string) $open_stage['stage_started_at'],
            $event_at,
            $calendar_id
        );
        $delay_minutes = round($delay_seconds / 60, 2);
        $on_time = (int) ($delay_seconds <= self::ASSIGNED_SLA_SECONDS);

        $DB->update(
            self::TABLE,
            [
                'users_id_assign'          => $user_id,
                'technician_name'          => self::getUserDisplayName($user_id),
                'first_assigned_at'        => $event_at,
                'assignment_delay_seconds' => $delay_seconds,
                'assignment_delay_minutes' => $delay_minutes,
                'assigned_on_time'         => $on_time,
                'is_open'                  => 0,
                'close_reason'             => 'assigned',
            ],
            ['id' => $stage_id]
        );

        if (!$from_backfill) {
            self::refreshOpenStageMetadata($ticket_id);
        }
    }

    private static function createStage(int $ticket_id, int $group_id, string $started_at): int
    {
        global $DB;

        $ticket_snapshot = self::getTicketSnapshot($ticket_id);
        if ($ticket_snapshot === null) {
            return 0;
        }

        $entities_id = (int) ($ticket_snapshot['entities_id'] ?? 0);
        $calendar_id = self::resolveCalendarForGroup($group_id, $entities_id);
        $deadline_at = self::computeStageDeadline($started_at, $calendar_id);

        $DB->insert(
            self::TABLE,
            [
                'tickets_id'        => $ticket_id,
                'entities_id'       => $entities_id,
                'ticket_name'       => (string) ($ticket_snapshot['name'] ?? ''),
                'ticket_date'       => $ticket_snapshot['date'] ?? null,
                'requester_names'   => self::getRequesterNames($ticket_id),
                'groups_id'         => $group_id,
                'group_name'        => self::getGroupName($group_id),
                'calendars_id'      => $calendar_id,
                'users_id_assign'   => 0,
                'technician_name'   => '',
                'stage_started_at'  => $started_at,
                'stage_deadline_at' => $deadline_at,
                'is_open'           => 1,
                'close_reason'      => 'awaiting_assignment',
            ]
        );

        return (int) $DB->insertId();
    }

    private static function closeStageWithoutAssignment(int $stage_id, string $reason): void
    {
        global $DB;

        if ($stage_id <= 0) {
            return;
        }

        $DB->update(
            self::TABLE,
            [
                'is_open'          => 0,
                'assigned_on_time' => 0,
                'close_reason'     => $reason,
            ],
            ['id' => $stage_id]
        );
    }

    private static function refreshOpenStageMetadata(int $ticket_id): void
    {
        global $DB;

        $open_stage = self::getOpenStage($ticket_id);
        if ($open_stage === null) {
            return;
        }

        $stage_id = (int) ($open_stage['id'] ?? 0);
        if ($stage_id <= 0) {
            return;
        }

        $ticket_snapshot = self::getTicketSnapshot($ticket_id);
        if ($ticket_snapshot === null) {
            return;
        }

        $DB->update(
            self::TABLE,
            [
                'entities_id'     => (int) ($ticket_snapshot['entities_id'] ?? 0),
                'ticket_name'     => (string) ($ticket_snapshot['name'] ?? ''),
                'ticket_date'     => $ticket_snapshot['date'] ?? null,
                'requester_names' => self::getRequesterNames($ticket_id),
            ],
            ['id' => $stage_id]
        );
    }

    private static function getOpenStage(int $ticket_id): ?array
    {
        global $DB;

        $iterator = $DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => [
                'tickets_id' => $ticket_id,
                'is_open'    => 1,
            ],
            'ORDER' => 'stage_started_at DESC, id DESC',
            'LIMIT' => 1,
        ]);

        if (count($iterator) === 0) {
            return null;
        }

        $row = $iterator->current();
        return is_array($row) ? $row : null;
    }

    private static function getStageById(int $stage_id): ?array
    {
        global $DB;

        $iterator = $DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => ['id' => $stage_id],
            'LIMIT' => 1,
        ]);

        if (count($iterator) === 0) {
            return null;
        }

        $row = $iterator->current();
        return is_array($row) ? $row : null;
    }

    private static function resetTicketAssignmentClock(int $ticket_id, int $group_id, string $event_at): void
    {
        global $DB;

        $ticket_snapshot = self::getTicketSnapshot($ticket_id);
        if ($ticket_snapshot === null) {
            return;
        }

        $entities_id = (int) ($ticket_snapshot['entities_id'] ?? 0);
        $calendar_id = self::resolveCalendarForGroup($group_id, $entities_id);
        $deadline_at = self::computeStageDeadline($event_at, $calendar_id);

        $DB->update(
            'glpi_tickets',
            [
                'time_to_own'                => $deadline_at,
                'takeintoaccountdate'        => null,
                'takeintoaccount_delay_stat' => 0,
            ],
            ['id' => $ticket_id]
        );
    }

    private static function getCurrentAssignedGroupId(int $ticket_id): int
    {
        global $DB;

        $iterator = $DB->request([
            'SELECT' => ['groups_id'],
            'FROM'   => 'glpi_groups_tickets',
            'WHERE'  => [
                'tickets_id' => $ticket_id,
                'type'       => CommonITILActor::ASSIGN,
            ],
            'ORDER'  => 'id DESC',
            'LIMIT'  => 1,
        ]);

        if (count($iterator) === 0) {
            return 0;
        }

        $row = $iterator->current();
        return (int) ($row['groups_id'] ?? 0);
    }

    private static function getTicketSnapshot(int $ticket_id): ?array
    {
        global $DB;

        $iterator = $DB->request([
            'SELECT' => ['id', 'entities_id', 'name', 'date'],
            'FROM'   => 'glpi_tickets',
            'WHERE'  => ['id' => $ticket_id],
            'LIMIT'  => 1,
        ]);

        if (count($iterator) === 0) {
            return null;
        }

        $row = $iterator->current();
        return is_array($row) ? $row : null;
    }

    private static function getGroupName(int $group_id): string
    {
        global $DB;

        if ($group_id <= 0) {
            return '';
        }

        $iterator = $DB->request([
            'SELECT' => ['name', 'completename'],
            'FROM'   => 'glpi_groups',
            'WHERE'  => ['id' => $group_id],
            'LIMIT'  => 1,
        ]);

        if (count($iterator) === 0) {
            return '';
        }

        $row = $iterator->current();
        $complete = trim((string) ($row['completename'] ?? ''));
        if ($complete !== '') {
            return $complete;
        }

        return trim((string) ($row['name'] ?? ''));
    }

    private static function getCalendarName(int $calendar_id): string
    {
        global $DB;

        if ($calendar_id <= 0) {
            return '';
        }

        $iterator = $DB->request([
            'SELECT' => ['name'],
            'FROM'   => 'glpi_calendars',
            'WHERE'  => ['id' => $calendar_id],
            'LIMIT'  => 1,
        ]);

        if (count($iterator) === 0) {
            return '';
        }

        $row = $iterator->current();
        return trim((string) ($row['name'] ?? ''));
    }

    private static function getUserDisplayName(int $user_id): string
    {
        global $DB;

        if ($user_id <= 0) {
            return '';
        }

        $iterator = $DB->request([
            'SELECT' => ['name', 'firstname', 'realname'],
            'FROM'   => 'glpi_users',
            'WHERE'  => ['id' => $user_id],
            'LIMIT'  => 1,
        ]);

        if (count($iterator) === 0) {
            return '';
        }

        $row = $iterator->current();
        return self::formatUserDisplayName($row);
    }

    private static function getRequesterNames(int $ticket_id): string
    {
        global $DB;

        $iterator = $DB->request([
            'SELECT'    => [
                'glpi_tickets_users.users_id',
                'glpi_tickets_users.alternative_email',
                'glpi_users.name',
                'glpi_users.firstname',
                'glpi_users.realname',
            ],
            'FROM'      => 'glpi_tickets_users',
            'LEFT JOIN' => [
                'glpi_users' => [
                    'FKEY' => [
                        'glpi_tickets_users' => 'users_id',
                        'glpi_users'         => 'id',
                    ],
                ],
            ],
            'WHERE'     => [
                'glpi_tickets_users.tickets_id' => $ticket_id,
                'glpi_tickets_users.type'       => CommonITILActor::REQUESTER,
            ],
            'ORDER'     => 'glpi_tickets_users.id ASC',
        ]);

        $names = [];
        foreach ($iterator as $row) {
            $user_id = (int) ($row['users_id'] ?? 0);
            if ($user_id > 0) {
                $display = self::formatUserDisplayName($row);
                if ($display !== '') {
                    $names[] = $display;
                    continue;
                }
            }

            $email = trim((string) ($row['alternative_email'] ?? ''));
            if ($email !== '') {
                $names[] = $email;
            }
        }

        return implode(' | ', array_unique($names));
    }

    private static function formatUserDisplayName(array $row): string
    {
        $first = trim((string) ($row['firstname'] ?? ''));
        $last = trim((string) ($row['realname'] ?? ''));
        $login = trim((string) ($row['name'] ?? ''));

        $name = trim($first . ' ' . $last);
        if ($name !== '') {
            return $name;
        }

        return $login;
    }

    private static function extractActorIdFromLogValue(string $value): int
    {
        if (preg_match('/\((\d+)\)\s*$/', $value, $matches) === 1) {
            return (int) $matches[1];
        }

        if (ctype_digit($value)) {
            return (int) $value;
        }

        return 0;
    }

    private static function getCurrentDatetime(): string
    {
        if (isset($_SESSION['glpi_currenttime']) && $_SESSION['glpi_currenttime'] !== '') {
            return self::normalizeDatetime((string) $_SESSION['glpi_currenttime']);
        }

        return date('Y-m-d H:i:s');
    }

    private static function normalizeDatetime(string $datetime): string
    {
        $timestamp = strtotime($datetime);
        if ($timestamp === false) {
            return date('Y-m-d H:i:s');
        }

        return date('Y-m-d H:i:s', $timestamp);
    }

    private static function resolveCalendarForGroup(int $group_id, int $entities_id): int
    {
        $group_calendar_id = self::getGroupCalendarId($group_id);
        if ($group_calendar_id > 0) {
            return $group_calendar_id;
        }

        return self::getCalendarFallbackFromEntity($entities_id);
    }

    private static function getCalendarFallbackFromEntity(int $entities_id): int
    {
        global $DB;

        if ($entities_id <= 0) {
            return 0;
        }

        $iterator = $DB->request([
            'SELECT' => ['calendars_id'],
            'FROM'   => 'glpi_entities',
            'WHERE'  => ['id' => $entities_id],
            'LIMIT'  => 1,
        ]);

        if (count($iterator) === 0) {
            return 0;
        }

        $row = $iterator->current();
        return (int) ($row['calendars_id'] ?? 0);
    }

    private static function computeStageDeadline(string $started_at, int $calendar_id): string
    {
        $calendar = self::getCalendarObject($calendar_id);
        if ($calendar instanceof Calendar) {
            $date = $calendar->computeEndDate($started_at, self::ASSIGNED_SLA_SECONDS);
            if (is_string($date) && $date !== '') {
                return self::normalizeDatetime($date);
            }
        }

        return self::normalizeDatetime(
            date('Y-m-d H:i:s', strtotime($started_at . ' +' . self::ASSIGNED_SLA_SECONDS . ' seconds'))
        );
    }

    private static function computeWorkingDelaySeconds(string $start, string $end, int $calendar_id): int
    {
        $start_ts = strtotime($start);
        $end_ts = strtotime($end);
        if ($start_ts === false || $end_ts === false || $end_ts <= $start_ts) {
            return 0;
        }

        $calendar = self::getCalendarObject($calendar_id);
        if ($calendar instanceof Calendar) {
            return max(0, (int) $calendar->getActiveTimeBetween($start, $end));
        }

        return max(0, $end_ts - $start_ts);
    }

    private static function getCalendarObject(int $calendar_id): ?Calendar
    {
        static $cache = [];

        if ($calendar_id <= 0) {
            return null;
        }

        if (array_key_exists($calendar_id, $cache)) {
            return $cache[$calendar_id];
        }

        $calendar = new Calendar();
        if (!$calendar->getFromDB($calendar_id)) {
            $cache[$calendar_id] = null;
            return null;
        }

        $cache[$calendar_id] = $calendar;
        return $calendar;
    }

    private static function calendarExists(int $calendar_id): bool
    {
        global $DB;

        if ($calendar_id <= 0) {
            return false;
        }

        $iterator = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_calendars',
            'WHERE'  => ['id' => $calendar_id],
            'LIMIT'  => 1,
        ]);

        return count($iterator) > 0;
    }

    private static function groupExists(int $group_id): bool
    {
        global $DB;

        if ($group_id <= 0) {
            return false;
        }

        $iterator = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_groups',
            'WHERE'  => ['id' => $group_id],
            'LIMIT'  => 1,
        ]);

        return count($iterator) > 0;
    }
}
