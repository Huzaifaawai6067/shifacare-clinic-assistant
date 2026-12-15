<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Database;

final class Doctor
{
    private static ?array $cache = null;

    /** @return array<int, array> keyed by doctor id */
    public function all(): array
    {
        if (self::$cache === null) {
            $rows = Database::pdo()->query('SELECT id, full_name, specialty, working_days, start_time, end_time FROM doctors ORDER BY id')->fetchAll();
            self::$cache = [];
            foreach ($rows as $row) {
                $row['id'] = (int) $row['id'];
                $row['days'] = array_map('intval', explode(',', $row['working_days']));
                self::$cache[$row['id']] = $row;
            }
        }
        return self::$cache;
    }

    public function find(int $id): ?array
    {
        return $this->all()[$id] ?? null;
    }

    public static function worksOn(array $doctor, int $isoWeekday): bool
    {
        return in_array($isoWeekday, $doctor['days'], true);
    }

    /** "Monday, Wednesday and Friday" */
    public static function daysLabel(array $doctor): string
    {
        $names = [1 => 'Monday', 2 => 'Tuesday', 3 => 'Wednesday', 4 => 'Thursday', 5 => 'Friday', 6 => 'Saturday', 7 => 'Sunday'];
        $list = array_map(static fn(int $d) => $names[$d], $doctor['days']);
        if ($doctor['days'] === [1, 2, 3, 4, 5]) {
            return 'Monday to Friday';
        }
        $last = array_pop($list);
        return $list ? implode(', ', $list) . ' and ' . $last : (string) $last;
    }

    public static function hoursLabel(array $doctor): string
    {
        return substr($doctor['start_time'], 0, 5) . ' to ' . substr($doctor['end_time'], 0, 5);
    }

    public static function publicView(array $doctor): array
    {
        return [
            'id'           => $doctor['id'],
            'name'         => $doctor['full_name'],
            'specialty'    => $doctor['specialty'],
            'working_days' => $doctor['days'],
            'days_label'   => self::daysLabel($doctor),
            'start_time'   => substr($doctor['start_time'], 0, 5),
            'end_time'     => substr($doctor['end_time'], 0, 5),
            'last_slot'    => date('H:i', strtotime($doctor['end_time']) - 1800),
        ];
    }
}
