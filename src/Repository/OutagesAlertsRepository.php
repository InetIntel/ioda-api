<?php
/**
 * This software is Copyright (c) 2013 The Regents of the University of
 * California. All Rights Reserved. Permission to copy, modify, and distribute this
 * software and its documentation for academic research and education purposes,
 * without fee, and without a written agreement is hereby granted, provided that
 * the above copyright notice, this paragraph and the following three paragraphs
 * appear in all copies. Permission to make use of this software for other than
 * academic research and education purposes may be obtained by contacting:
 *
 * Office of Innovation and Commercialization
 * 9500 Gilman Drive, Mail Code 0910
 * University of California
 * La Jolla, CA 92093-0910
 * (858) 534-5815
 * invent@ucsd.edu
 *
 * This software program and documentation are copyrighted by The Regents of the
 * University of California. The software program and documentation are supplied
 * "as is", without any accompanying services from The Regents. The Regents does
 * not warrant that the operation of the program will be uninterrupted or
 * error-free. The end-user understands that the program was developed for research
 * purposes and is advised not to rely exclusively on the program for any reason.
 *
 * IN NO EVENT SHALL THE UNIVERSITY OF CALIFORNIA BE LIABLE TO ANY PARTY FOR
 * DIRECT, INDIRECT, SPECIAL, INCIDENTAL, OR CONSEQUENTIAL DAMAGES, INCLUDING LOST
 * PROFITS, ARISING OUT OF THE USE OF THIS SOFTWARE AND ITS DOCUMENTATION, EVEN IF
 * THE UNIVERSITY OF CALIFORNIA HAS BEEN ADVISED OF THE POSSIBILITY OF SUCH
 * DAMAGE. THE UNIVERSITY OF CALIFORNIA SPECIFICALLY DISCLAIMS ANY WARRANTIES,
 * INCLUDING, BUT NOT LIMITED TO, THE IMPLIED WARRANTIES OF MERCHANTABILITY AND
 * FITNESS FOR A PARTICULAR PURPOSE. THE SOFTWARE PROVIDED HEREUNDER IS ON AN "AS
 * IS" BASIS, AND THE UNIVERSITY OF CALIFORNIA HAS NO OBLIGATIONS TO PROVIDE
 * MAINTENANCE, SUPPORT, UPDATES, ENHANCEMENTS, OR MODIFICATIONS.
 */

namespace App\Repository;

use App\Entity\MetadataEntity;
use App\Entity\MetadataEntityType;
use App\Entity\OutagesAlert;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\Persistence\ManagerRegistry;


class OutagesAlertsRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OutagesAlert::class);
    }

    /**
     * @param integer $from
     * @param integer $until
     * @param string|null $entityType
     * @param string|null $entityCode
     * @param string|null $datasource
     * @param string|null $relatedType
     * @param string|null $relatedCode
     * @return mixed
     */
    /**
     * Stream matching alerts from PostgreSQL without Doctrine UnitOfWork overhead.
     *
     * @param integer $from
     * @param integer $until
     * @param string|null $entityType
     * @param string|null $entityCode
     * @param string|null $datasource
     * @param string|null $relatedType
     * @param string|null $relatedCode
     * @param int|null $extwindow
     * @param string[] $ignoredMethods Methods to exclude in SQL (from *.method patterns)
     * @return \Generator|OutagesAlert[]
     */
    public function iterateAlerts(
        $from, $until,
        ?string $entityType, ?string $entityCode, ?string $datasource=null,
        ?string $relatedType=null, ?string $relatedCode=null,
        ?int $extwindow=0, array $ignoredMethods=[], bool $orderByEntity=false): \Generator
    {
        $conn = $this->getEntityManager()->getConnection();

        $conditions = [];
        $params = [];
        $types = [];

        if ($from) {
            $conditions[] = 'a.time >= :from';
            $params['from'] = (int)$from - $extwindow;
        }
        if ($until) {
            $conditions[] = 'a.time <= :until';
            $params['until'] = (int)$until + $extwindow;
        }
        if ($datasource) {
            $conditions[] = 'a.fqid LIKE :datasource';
            $params['datasource'] = '%' . $datasource . '%';
        }
        if (!empty($ignoredMethods)) {
            $conditions[] = 'a.method NOT IN (:ignoredMethods)';
            $params['ignoredMethods'] = $ignoredMethods;
            $types['ignoredMethods'] = ArrayParameterType::STRING;
        }
        if (isset($entityType)) {
            $conditions[] = 'a.meta_type = :metaType';
            $params['metaType'] = $entityType;
        }
        if (isset($entityCode)) {
            $conditions[] = 'a.meta_code IN (:codes)';
            $params['codes'] = explode(',', $entityCode);
            $types['codes'] = ArrayParameterType::STRING;
        }
        if (isset($relatedType) || isset($relatedCode)) {
            $relConditions = ['r.from_id = m.id'];
            if (isset($relatedType)) {
                $relConditions[] = 'omt.type = :relatedType';
                $params['relatedType'] = $relatedType;
            }
            if (isset($relatedCode)) {
                $relConditions[] = 'om.code = :relatedCode';
                $params['relatedCode'] = $relatedCode;
            }
            $conditions[] = 'EXISTS ('
                . 'SELECT 1 FROM mddb_entity_relationship r '
                . 'INNER JOIN mddb_entity om ON om.id = r.to_id '
                . 'INNER JOIN mddb_entity_type omt ON om.type_id = omt.id '
                . 'WHERE ' . implode(' AND ', $relConditions)
                . ')';
        }

        $sql = 'SELECT '
            . 'a.id, a.fqid, a.name, a.query_time, a.time, a.level, a.method, '
            . 'a.condition, a.value, a.history_value, a.meta_type, a.meta_code, '
            . 'm.id AS meta_id, m.code AS m_code, m.name AS m_name, '
            . 'mt.id AS mt_id, mt.type AS mt_type '
            . 'FROM watchtower_alert a '
            . 'INNER JOIN mddb_entity m ON a.meta_code = m.code '
            . 'INNER JOIN mddb_entity_type mt ON m.type_id = mt.id AND mt.type = a.meta_type';

        if (!empty($conditions)) {
            $sql .= ' WHERE ' . implode(' AND ', $conditions);
        }

        $sql .= $orderByEntity
            ? ' ORDER BY a.meta_type ASC, a.meta_code ASC, a.time ASC'
            : ' ORDER BY a.time ASC';

        $result = $conn->executeQuery($sql, $params, $types);

        // Hydrate lightweight objects outside Doctrine's UnitOfWork and reuse
        // MetadataEntity/MetadataEntityType instances to keep memory low.
        $entities = [];
        $entityTypes = [];

        try {
            foreach ($result->iterateAssociative() as $row) {
                $typeId = (int)$row['mt_id'];
                if (!isset($entityTypes[$typeId])) {
                    $type = new MetadataEntityType();
                    $type->setId($typeId);
                    $type->setType($row['mt_type']);
                    $entityTypes[$typeId] = $type;
                }

                $metaId = (int)$row['meta_id'];
                if (!isset($entities[$metaId])) {
                    $entity = new MetadataEntity();
                    $entity->setId($metaId);
                    $entity->setCode($row['m_code']);
                    if ($row['m_name'] !== null) {
                        $entity->setName($row['m_name']);
                    }
                    $entity->setType($entityTypes[$typeId]);
                    $entities[$metaId] = $entity;
                }

                $alert = new OutagesAlert();
                $alert->setId((int)$row['id']);
                $alert->setFqid($row['fqid']);
                $alert->setName($row['name']);
                $alert->setQueryTime((int)$row['query_time']);
                $alert->setTime((int)$row['time']);
                $alert->setLevel($row['level']);
                $alert->setMethod($row['method']);
                if ($row['condition'] !== null) {
                    $alert->setCondition($row['condition']);
                }
                $alert->setValue((float)$row['value']);
                $alert->setHistoryValue((float)$row['history_value']);
                $alert->setMetaType($row['meta_type']);
                $alert->setMetaCode($row['meta_code']);
                $alert->setEntity($entities[$metaId]);

                yield $alert;
            }
        } finally {
            $result->free();
        }
    }

    /**
     * @param integer $from
     * @param integer $until
     * @param string|null $entityType
     * @param string|null $entityCode
     * @param string|null $datasource
     * @param string|null $relatedType
     * @param string|null $relatedCode
     * @param int|null $extwindow
     * @return OutagesAlert[]
     */
    public function findAlerts(
        $from, $until,
        ?string $entityType, ?string $entityCode, ?string $datasource=null,
        ?string $relatedType=null, ?string $relatedCode=null,
        ?int $extwindow=0)
    {
        return iterator_to_array($this->iterateAlerts(
            $from, $until, $entityType, $entityCode, $datasource,
            $relatedType, $relatedCode, $extwindow
        ), false);
    }
}
