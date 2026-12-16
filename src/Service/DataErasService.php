<?php
/*
 * This source code is Copyright (c) 2024 Georgia Tech Research
 * Corporation. All Rights Reserved. Permission to copy, modify, and distribute
 * this software and its documentation for academic research and education
 * purposes, without fee, and without a written agreement is hereby granted,
 * provided that the above copyright notice, this paragraph and the following
 * three paragraphs appear in all copies. Permission to make use of this
 * software for other than academic research and education purposes may be
 * obtained by contacting:
 *
 *  Office of Technology Licensing
 *  Georgia Institute of Technology
 *  926 Dalney Street, NW
 *  Atlanta, GA 30318
 *  404.385.8066
 *  techlicensing@gtrc.gatech.edu
 *
 * This software program and documentation are copyrighted by Georgia Tech
 * Research Corporation (GTRC). The software program and documentation are
 * supplied "as is", without any accompanying services from GTRC. GTRC does
 * not warrant that the operation of the program will be uninterrupted or
 * error-free. The end-user understands that the program was developed for
 * research purposes and is advised not to rely exclusively on the program for
 * any reason.
 *
 * IN NO EVENT SHALL GEORGIA TECH RESEARCH CORPORATION BE LIABLE TO ANY PARTY FOR
 * DIRECT, INDIRECT, SPECIAL, INCIDENTAL, OR CONSEQUENTIAL DAMAGES, INCLUDING
 * LOST PROFITS, ARISING OUT OF THE USE OF THIS SOFTWARE AND ITS DOCUMENTATION,
 * EVEN IF GEORGIA TECH RESEARCH CORPORATION HAS BEEN ADVISED OF THE POSSIBILITY
 * OF SUCH DAMAGE. GEORGIA TECH RESEARCH CORPORATION SPECIFICALLY DISCLAIMS ANY
 * WARRANTIES, INCLUDING, BUT NOT LIMITED TO, THE IMPLIED WARRANTIES OF
 * MERCHANTABILITY AND FITNESS FOR A PARTICULAR PURPOSE. THE SOFTWARE PROVIDED
 * HEREUNDER IS ON AN "AS IS" BASIS, AND  GEORGIA TECH RESEARCH CORPORATION HAS
 * NO OBLIGATIONS TO PROVIDE MAINTENANCE, SUPPORT, UPDATES, ENHANCEMENTS, OR
 * MODIFICATIONS.
 *
 * This source code is part of the IODA software. The original IODA software
 * is Copyright (c) 2013 The Regents of the University of California. All rights
 * reserved. Permission to copy, modify, and distribute this software for
 * academic research and education purposes is subject to the conditions and
 * copyright notices in the source code files and in the included LICENSE file.
 */

namespace App\Service;

use App\Entity\DataEraEntity;
use App\Repository\DataErasRepository;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

class DataErasService {
    const CACHE_TTL = 3600; // 1 hour

    private $repo;
    private $cache;

    public function __construct(DataErasRepository $erasRepo, CacheInterface $cache)
    {
        $this->repo = $erasRepo;
        $this->cache = $cache;
    }

    public function getEras($datasource, $entitytype, $from, $until)
    {
        if ($from <= 0) {
            return [];
        }

        $cacheKey = 'data_eras_' . sha1(strtolower($datasource) . '|' . strtolower($entitytype));
        $allEras = $this->cache->get($cacheKey, function (ItemInterface $item) use ($datasource, $entitytype) {
            $item->expiresAfter(self::CACHE_TTL);
            return $this->repo->findAllErasForDatasourceAndType((string)$datasource, (string)$entitytype);
        });

        $matching = [];
        foreach ($allEras as $era) {
            $s = $era->getStartTime();
            $e = $era->getEndTime();
            if (($s <= $from && ($e > $from || $e < 0)) ||
                ($s < $until && ($e > $until || $e < 0)) ||
                ($s <= $from && $e > $until)) {
                $matching[] = $era;
            }
        }

        return $matching;
    }
}

