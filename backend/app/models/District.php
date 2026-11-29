<?php
declare(strict_types=1);

namespace App\Models;

use App\Config\Database;
use PDO;

/**
 * District Model for querying the 38 districts of Tamil Nadu.
 */
final class District
{
    private PDO $db;

    public function __construct(?PDO $db = null)
    {
        $this->db = $db ?? Database::getConnection();
    }

    /**
     * Fetch all active districts of Tamil Nadu ordered by English name.
     *
     * @param string|null $region Optional region filter (North, South, Central, West)
     * @return array<int, array<string, mixed>>
     */
    public function getAll(?string $region = null): array
    {
        if ($region !== null && $region !== '') {
            $sql = 'SELECT id, district_code, name_en, name_ta, headquarters_en, headquarters_ta, region
                    FROM districts
                    WHERE is_active = :is_active AND region = :region
                    ORDER BY name_en ASC';
            $stmt = $this->db->prepare($sql);
            $stmt->bindValue(':is_active', 1, PDO::PARAM_INT);
            $stmt->bindValue(':region', $region, PDO::PARAM_STR);
        } else {
            $sql = 'SELECT id, district_code, name_en, name_ta, headquarters_en, headquarters_ta, region
                    FROM districts
                    WHERE is_active = :is_active
                    ORDER BY name_en ASC';
            $stmt = $this->db->prepare($sql);
            $stmt->bindValue(':is_active', 1, PDO::PARAM_INT);
        }

        $stmt->execute();
        return $stmt->fetchAll();
    }
}
