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

namespace App\Service;


use App\Entity\OutagesAlert;
use App\Repository\OutagesAlertsRepository;

class OutagesAlertsService
{
    /**
     * @var OutagesAlertsRepository
     */
    private $repo;

    /**
     * @var MetadataEntitiesService
     */
    private $metadataService;

    /**
     * @var DatasourceService
     */
    private $datasourceService;

    public function __construct(OutagesAlertsRepository $outagesAlertsRepository,
                                MetadataEntitiesService $metadataEntitiesService,
                                DatasourceService $datasourceService)
    {
        $this->repo = $outagesAlertsRepository;
        $this->metadataService = $metadataEntitiesService;
        $this->datasourceService = $datasourceService;
    }

    /**
     * Extract wildcard method names (*.method) that can be pushed down to SQL.
     *
     * @return string[]
     */
    private function extractSqlIgnoredMethods(?string $ignoreMethods): array
    {
        if ($ignoreMethods === null || $ignoreMethods === '') {
            return [];
        }

        $sqlMethods = [];
        foreach (explode(",", $ignoreMethods) as $pattern) {
            if (strpos($pattern, '*.') === 0) {
                $sqlMethods[] = substr($pattern, 2);
            }
        }
        return array_values(array_unique($sqlMethods));
    }

    private function isAlertIgnored(OutagesAlert $al, array $ignorePatterns): bool
    {
        $ds = $al->getDatasource();
        if ($ds === null) {
            $ds = $this->datasourceService->fqidToDatasourceName($al->getFqid());
            $al->setDatasource($ds);
        }

        $lookup = $ds . "." . $al->getMethod();
        if (in_array($lookup, $ignorePatterns, true)) {
            return true;
        }
        if (in_array($ds . ".*", $ignorePatterns, true)) {
            return true;
        }
        if (in_array("*." . $al->getMethod(), $ignorePatterns, true)) {
            return true;
        }
        return false;
    }

    /**
     * Stream filtered and squashed alerts without holding all raw alerts in memory.
     *
     * @return \Generator|OutagesAlert[]
     */
    public function iterateAlerts(
        $from, $until, $entityType, $entityCode,
        $datasource, $page=0,
        $relatedType=null, $relatedCode=null, $ignoreMethods=null,
        $extendWindow=0, bool $orderByEntity=false
    ): \Generator {
        $ignorePatterns = ($ignoreMethods !== null && $ignoreMethods !== '') ? explode(",", $ignoreMethods) : [];
        $sqlIgnoredMethods = $this->extractSqlIgnoredMethods($ignoreMethods);
        $currentLevel = [];

        if ($relatedType != null) {
            $entities = $this->metadataService->search($entityType, $entityCode, null, null, $page, false, $relatedType, $relatedCode);
            $codes = [];
            foreach ($entities as $entity) {
                $codes[] = $entity->getCode();
            }
            $code_chunks = array_chunk($codes, 1000, true);
            foreach ($code_chunks as $code_chunk) {
                $stream = $this->repo->iterateAlerts(
                    $from, $until, $entityType, implode(",", $code_chunk),
                    $datasource, null, null, $extendWindow, $sqlIgnoredMethods, $orderByEntity
                );
                yield from $this->filterAndSquashStream($stream, $ignorePatterns, $currentLevel, $orderByEntity);
            }
        } else {
            $stream = $this->repo->iterateAlerts(
                $from, $until, $entityType, $entityCode,
                $datasource, $relatedType, $relatedCode, $extendWindow, $sqlIgnoredMethods, $orderByEntity
            );
            yield from $this->filterAndSquashStream($stream, $ignorePatterns, $currentLevel, $orderByEntity);
        }
    }

    /**
     * @return \Generator|OutagesAlert[]
     */
    private function filterAndSquashStream(
        iterable $stream,
        array $ignorePatterns,
        array &$currentLevel,
        bool $orderByEntity = false
    ): \Generator {
        $lastEntityKey = null;

        foreach ($stream as $alert) {
            if ($orderByEntity) {
                $entityKey = $alert->getMetaType() . $alert->getMetaCode();
                if ($entityKey !== $lastEntityKey) {
                    $currentLevel = [];
                    $lastEntityKey = $entityKey;
                }
            }

            $alert->setDatasource($this->datasourceService->fqidToDatasourceName($alert->getFqid()));

            if (!empty($ignorePatterns) && $this->isAlertIgnored($alert, $ignorePatterns)) {
                continue;
            }

            $alertId = $alert->getFqid() . $alert->getMetaType() . $alert->getMetaCode();
            $level = $alert->getLevel();

            if (!array_key_exists($alertId, $currentLevel)) {
                $currentLevel[$alertId] = $level;
                yield $alert;
            } else {
                $cl = $currentLevel[$alertId];
                if (($cl == "critical" && $level == "normal") ||
                    ($cl != "critical" && $cl != $level)) {
                    // N->W[->C], N->C, C->N
                    $currentLevel[$alertId] = $level;
                    yield $alert;
                }
            }
        }
    }

    /**
     * @param $from
     * @param $until
     * @param $entityType
     * @param $entityCode
     * @param $datasource
     * @param null $limit
     * @param int $page
     * @param null $relatedType
     * @param null $relatedCode
     * @param null $ignoreMethods
     * @param int $extendWindow
     * @return OutagesAlert[]
     */
    public function findAlerts($from, $until, $entityType, $entityCode,
            $datasource, $limit=null, $page=0,
            $relatedType=null, $relatedCode=null, $ignoreMethods=null,
            $extendWindow=0
            )
    {
        $pageNum = (int)($page ?? 0);
        $maxResults = $limit ? (int)$limit * ($pageNum + 1) : null;
        $alerts = [];

        $stream = $this->iterateAlerts(
            $from, $until, $entityType, $entityCode,
            $datasource, $page, $relatedType, $relatedCode,
            $ignoreMethods, $extendWindow
        );

        foreach ($stream as $alert) {
            $alerts[] = $alert;
            if ($maxResults !== null && count($alerts) >= $maxResults) {
                break;
            }
        }

        if ($limit) {
            $alerts = array_slice($alerts, (int)$limit * $pageNum, (int)$limit);
        }

        return $alerts;
    }
}
