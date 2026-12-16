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


use App\Entity\OutagesEvent;
use App\Entity\OutagesSummary;
use App\Repository\OutagesAlertsRepository;

class OutagesEventsService
{
    /**
     * @var OutagesAlertsRepository
     */
    private $repo;

    /**
     * @var DatasourceService
     */
    private $datasourceService;

    public function __construct(OutagesAlertsRepository $outagesAlertsRepository, DatasourceService $datasourceService)
    {
        $this->repo = $outagesAlertsRepository;
        $this->datasourceService = $datasourceService;
    }

    private function cmpEvent($a, $b) {
        return $a['from'] - $b['from'];
    }

    private function cmpEventObj($a, $b) {
        return $a->getFrom() - $b->getFrom();
    }

    /**
     * Merge overlapping events and calculate overall scores.
     *
     * @param $eventMap
     * @return array
     */
    private function mergeOverlappingEvents($eventMap, $meritCutoff, bool $trackAlerts = true): array
    {
        if (!count($eventMap)) {
            return [];
        }
        // prepare merged-event data fields (fqScore)
        $allEvents = [];
        foreach (array_keys($eventMap) as $aId) {
            foreach ($eventMap[$aId] as $event) {
                $fqid = $event['fqid'];
                $event['fqScores'] = [
                    $fqid => $event['score'],
                ];
                $event['score'] = 1; // used in multiplication below
                $event['sources'] = [$event['source'] => true];
                $allEvents[] = $event;
            }
        }
        if (!count($allEvents)) {
            return [];
        }

        // sort by from time
        usort($allEvents, [
            'App\Service\OutagesEventsService',
            'cmpEvent'
        ]);

        $merged = [];
        $merged[] = array_shift($allEvents); // get the first event out
        foreach ($allEvents as $event) {
            $lastEvent = array_pop($merged); // pop the latest event (last one is the latest)

            if ($lastEvent['until'] < $event['from']) {
                // current event starts after the last event ends
                // no overlap, just add as-is
                $merged[] = $lastEvent; // put back the popped last event
                $merged[] = $event; // push the current event into merged events array
            } else {
                // current event starts before the last merged event ends
                // modify the last merged event and push it back

                // update end time
                if ($lastEvent['until'] < $event['until']) {
                    // need to extend last merged event's ends time
                    $lastEvent['until'] = $event['until'];
                }

                // update score from each individual data source.
                // we use the *largest score* for a datasource as the merged-event's score for that data source.
                $eFqid = $event['fqid'];
                if (!array_key_exists($eFqid, $lastEvent['fqScores']) ||
                    $lastEvent['fqScores'][$eFqid] < $event['fqScores'][$eFqid]) {
                    $lastEvent['fqScores'][$eFqid] = $event['fqScores'][$eFqid];
                }

                if ($lastEvent['method'] !== $event['method']) {
                    $lastEvent['method'] = 'multiple';
                }
                if ($lastEvent['source'] !== $event['source']) {
                    $lastEvent['source'] = 'overall';
                }
                if ($trackAlerts) {
                    $lastEvent['alerts'] = array_merge($lastEvent['alerts'], $event["alerts"]);
                }

                $lastEvent['sources'][$event['source']] = true;
                // put back the popped last merged event
                // essentially, we updated the last merged event in this block
                $merged[] = $lastEvent;
            }
        }

        // for each merged event, we multiply the largest score of each data source to get the overall score
        // also take the opportunity to remove any long running, lingering
        // events that are telescope only as these are probably erroneous
        foreach ($merged as $key => &$event) {
            $sources = array_keys($event['sources']);
            $isOnlyMerit = (count($sources) === 1 && $sources[0] === "merit-nt");
            if ($isOnlyMerit && $event['from'] < $meritCutoff) {
                unset($merged[$key]);
                continue;
            }

            foreach (array_keys($event['fqScores']) as $fqid) {
                $event['score'] *= $event['fqScores'][$fqid];
            }
        }

        return $merged;
    }

    /**
     * Group alerts by entity.
     *
     * @param $alerts
     * @return array
     */
    public function groupAlertsByEntity($alerts): array
    {
        $res = [];
        foreach($alerts as $alert){
            $entity_id = $alert->getMetaType() . $alert->getMetaCode();
            if(!array_key_exists($entity_id, $res)){
                $res[$entity_id] = array();
            }
            $res[$entity_id][] = $alert;
        }
        return $res;
    }

    /**
     * Group alerts by entity.
     *
     * @param $events
     * @return array
     */
    public function groupEventsByEntity($events): array
    {
        $res = [];
        foreach($events as $event){
            $entity_id = $event->getEntity()->getId();
            if(!array_key_exists($entity_id, $res)){
                $res[$entity_id] = array();
            }
            $res[$entity_id][] = $event;
        }
        return $res;
    }

    /**
     * Build OutagesEvent objects directly from an entity-ordered alert stream
     * without buffering all raw alerts in memory.
     *
     * @return OutagesEvent[]
     */
    public function buildEventsObjectsFromStream(
        iterable $alerts,
        $includeAlerts,
        $format,
        $from,
        $until,
        $limit,
        $mergeOverlap=false,
        $page=0,
        $orderByAttr="time",
        $orderByOrder="asc",
        bool $groupedByEntity=true
    ): array {
        if (!$groupedByEntity) {
            $buffered = [];
            foreach ($alerts as $a) {
                $buffered[] = $a;
            }
            return $this->buildEventsObjects($buffered, $includeAlerts, $format, $from, $until, $limit, $mergeOverlap, $page, $orderByAttr, $orderByOrder);
        }

        $res = [];
        $meritCutoff = $from - (3 * 24 * 60 * 60);
        $trackAlerts = (bool)$includeAlerts;

        $currentEntityKey = null;
        $currentEntity = null;
        $currentEvents = [];
        $currentCurEvents = [];

        foreach ($alerts as $a) {
            $entityKey = $a->getMetaType() . $a->getMetaCode();
            if ($currentEntityKey !== null && $entityKey !== $currentEntityKey) {
                $this->appendEventObjectsForEntity(
                    $res, $currentEntity, $currentEvents, $currentCurEvents,
                    $includeAlerts, $format, $until, $mergeOverlap, $meritCutoff, $trackAlerts
                );
                $currentEvents = [];
                $currentCurEvents = [];
            }
            $currentEntityKey = $entityKey;
            $currentEntity = $a->getEntity();
            $this->processAlertIntoEventMap($a, $from, $until, $currentEvents, $currentCurEvents, $trackAlerts);
        }

        if ($currentEntityKey !== null) {
            $this->appendEventObjectsForEntity(
                $res, $currentEntity, $currentEvents, $currentCurEvents,
                $includeAlerts, $format, $until, $mergeOverlap, $meritCutoff, $trackAlerts
            );
        }

        return $this->sortAndSliceEvents($res, $limit, $page, $orderByAttr, $orderByOrder);
    }

    private function appendEventObjectsForEntity(
        array &$res,
        $entity,
        array &$events,
        array &$curEvents,
        $includeAlerts,
        $format,
        $until,
        bool $mergeOverlap,
        int $meritCutoff,
        bool $trackAlerts
    ): void {
        $this->finalizeOpenEvents($until, $events, $curEvents);
        $eventMap = array_filter($events);
        if (!$eventMap) {
            return;
        }

        $rawEvents = [];
        if ($mergeOverlap) {
            $rawEvents = $this->mergeOverlappingEvents($eventMap, $meritCutoff, $trackAlerts);
        } else {
            foreach ($eventMap as $groupEvents) {
                foreach ($groupEvents as $event) {
                    $rawEvents[] = $event;
                }
            }
        }

        foreach ($rawEvents as $event) {
            $ev = new OutagesEvent(
                $event['from'],
                $event['until'],
                $event['alerts'],
                $event['score'],
                $format,
                $includeAlerts,
                $event['X-Overlaps-Window'],
                $mergeOverlap
            );
            $ev->setEntity($entity);
            $ev->setMethod($event['method']);
            $ev->setDatasource($event['source'] ?? 'unknown');
            $res[] = $ev;
        }
    }

    /**
     * @param $alerts
     * @param $includeAlerts
     * @param $format
     * @param $from
     * @param $until
     * @param $limit
     * @param bool $mergeOverlap
     * @param int $page
     * @param string $orderByAttr
     * @param string $orderByOrder
     * @return OutagesEvent[]
     */
    public function buildEventsObjects($alerts, $includeAlerts, $format, $from, $until, $limit, $mergeOverlap=false, $page=0, $orderByAttr="time", $orderByOrder="asc"): array
    {
        $res = [];
        $raw_events = [];
        $meritCutoff = $from - (3 * 24 * 60 * 60);
        $trackAlerts = (bool)$includeAlerts;

        $alertGroups = $this->groupAlertsByEntity($alerts);
        foreach($alertGroups as $entity_id => $groupAlerts) {
            $eventMap = $this->buildEvents($groupAlerts, $from, $until, "score", $trackAlerts);
            if ($mergeOverlap) {
                $merged = $this->mergeOverlappingEvents($eventMap, $meritCutoff, $trackAlerts);
            } else {
                $merged = [];
                foreach ($eventMap as $id => $events) {
                    foreach ($events as $event) {
                        $merged[] = $event;
                    }
                }
            }
            $entity = $groupAlerts[0]->getEntity();
            foreach ($merged as $event) {
                $ev = new OutagesEvent($event['from'], $event['until'],
                    $event['alerts'], $event['score'], $format, $includeAlerts, $event['X-Overlaps-Window'], $mergeOverlap);
                $ev->setEntity($entity);
                $ev->setMethod($event['method']);
                $ev->setDatasource($event['source'] ?? 'unknown');
                $res[] = $ev;
            }
        }

        return $this->sortAndSliceEvents($res, $limit, $page, $orderByAttr, $orderByOrder);
    }

    private function sortAndSliceEvents(array $res, $limit, $page, $orderByAttr, $orderByOrder): array
    {
        // source events
        if($orderByAttr=="score"){
            usort($res,
                function ($a, $b) {
                    return ($a->getScore() > $b->getScore() );
                }
            );
        } else if ($orderByAttr=="name") {
            usort($res,
                function ($a, $b) {
                    return strcmp($a->getEntity()->getName(), $b->getEntity()->getName() );
                }
            );
        } else if ($orderByAttr=="time") {
            usort($res,
                function ($a, $b) {
                    return ($a->getFrom() > $b->getFrom() );
                }
            );
        }

        if ($orderByOrder == "desc"){
            $res = array_reverse($res);
        }

        if ($limit) {
            $res = array_slice($res, $limit*$page, $limit);
        }

        return $res;
    }

    /**
     * Compute summary scores.
     *
     * In a summary, the score of each data source is the sum of all scores of events for the corresponding data source.
     * The overall score for the summary of the sum of all the overall scores for the merged events.
     *
     * @param array $events
     *
     * @return array
     */
    private function computeSummaryScores(array &$events, int $meritCutoff, bool $trackAlerts = true): array
    {
        $res = [];
        foreach (array_keys($events) as $aId) {
            foreach ($events[$aId] as &$e) {
		$ds = $this->datasourceService->fqidToDatasourceName($e['fqid']);
                $ds = $ds . "." . $e['method']; 
                if (!array_key_exists($ds, $res)) {
                    $res[$ds] = 0;
                }
                $res[$ds] += $e['score'];
            }
        }

        $merged = $this->mergeOverlappingEvents($events, $meritCutoff, $trackAlerts);
        $total = 0;
        foreach ($merged as $event) {
            $total += $event['score'];
        }
        $res["overall"] = $total;
        return $res;
    }

    private function countEventsFromMap($eventMap): int {
        $count=0;
        foreach($eventMap as $aid => $events){
            $count += count($events);
        }
        return $count;
    }

    /**
     * Build outage summaries directly from a stream of alerts without holding
     * all raw OutagesAlert objects or per-event alert lists in memory.
     *
     * @return OutagesSummary[]
     */
    public function buildEventsSummaryFromStream(iterable $alerts, $from, $until, $limit, $page=0, $orderByAttr="score", $orderByOrder="asc", bool $groupedByEntity=false): array
    {
        $meritCutoff = $from - (3 * 24 * 60 * 60);
        if ($orderByAttr == "time") {
            $orderByAttr = "score";
        }

        $res = [];

        if ($groupedByEntity) {
            $currentEntityKey = null;
            $currentEntity = null;
            $currentEvents = [];
            $currentCurEvents = [];

            foreach ($alerts as $a) {
                $entityKey = $a->getMetaType() . $a->getMetaCode();
                if ($currentEntityKey !== null && $entityKey !== $currentEntityKey) {
                    $this->appendSummaryForEntity(
                        $res, $currentEntity, $currentEvents, $currentCurEvents,
                        $until, $meritCutoff
                    );
                    $currentEvents = [];
                    $currentCurEvents = [];
                }
                $currentEntityKey = $entityKey;
                $currentEntity = $a->getEntity();
                $this->processAlertIntoEventMap(
                    $a, $from, $until, $currentEvents, $currentCurEvents, false
                );
            }

            if ($currentEntityKey !== null) {
                $this->appendSummaryForEntity(
                    $res, $currentEntity, $currentEvents, $currentCurEvents,
                    $until, $meritCutoff
                );
            }
        } else {
            $eventsByEntity = [];
            $curEventsByEntity = [];
            $entities = [];

            foreach ($alerts as $a) {
                $entityKey = $a->getMetaType() . $a->getMetaCode();
                if (!array_key_exists($entityKey, $eventsByEntity)) {
                    $eventsByEntity[$entityKey] = [];
                    $curEventsByEntity[$entityKey] = [];
                    $entities[$entityKey] = $a->getEntity();
                }
                $this->processAlertIntoEventMap(
                    $a, $from, $until,
                    $eventsByEntity[$entityKey],
                    $curEventsByEntity[$entityKey],
                    false
                );
            }

            foreach (array_keys($eventsByEntity) as $entityKey) {
                $this->appendSummaryForEntity(
                    $res, $entities[$entityKey], $eventsByEntity[$entityKey],
                    $curEventsByEntity[$entityKey], $until, $meritCutoff
                );
                unset($eventsByEntity[$entityKey], $curEventsByEntity[$entityKey], $entities[$entityKey]);
            }
        }

        return $this->sortAndSliceSummaries($res, $limit, $page, $orderByAttr, $orderByOrder);
    }

    private function appendSummaryForEntity(
        array &$res,
        $entity,
        array &$events,
        array &$curEvents,
        $until,
        int $meritCutoff
    ): void {
        $this->finalizeOpenEvents($until, $events, $curEvents);
        $eventmap = array_filter($events);
        if ($eventmap) {
            $scores = $this->computeSummaryScores($eventmap, $meritCutoff, false);
            $res[] = new OutagesSummary($scores, $entity, $this->countEventsFromMap($eventmap));
        }
    }

    /**
     * Summarize all events during the time period by entities. One summary per
     * entitiy for the entire time period.
     *
     * @param array $alerts an array of alerts to build events from
     * @param int $from
     * @param int $until
     * @param int $limit
     * @param int|null $page
     * @param string|null $orderByAttr
     * @param string|null $orderByOrder
     * @return OutagesSummary[]
     */
    public function buildEventsSummary($alerts, $from, $until, $limit, $page=0, $orderByAttr="score", $orderByOrder="asc"): array
    {
        $meritCutoff = $from - (3 * 24 * 60 * 60);
        if($orderByAttr=="time"){
            $orderByAttr="score";
        }
        $res = [];

        // first group all alerts by entity and process each entity's alerts
        // separately to build events and then summary
        $alertGroups = $this->groupAlertsByEntity($alerts);
        foreach($alertGroups as $entity_id => $alerts){
            // all alerts here have the entity
            $eventmap = $this->buildEvents($alerts, $from, $until, "score", false);
            if(!$eventmap){
                continue;
            }
            $scores = $this->computeSummaryScores($eventmap, $meritCutoff, false);
            $res[] = new OutagesSummary($scores, $alerts[0]->getEntity(), $this->countEventsFromMap($eventmap));
        }

        return $this->sortAndSliceSummaries($res, $limit, $page, $orderByAttr, $orderByOrder);
    }

    private function sortAndSliceSummaries(array $res, $limit, $page, $orderByAttr, $orderByOrder): array
    {
        if($orderByAttr=="score"){
            usort($res,
                function ($a, $b) {
                    return ($a->getScores()["overall"] > $b->getScores()["overall"] );
                }
            );
        } else if ($orderByAttr=="name") {
            usort($res,
                function ($a, $b) {
                    return strcmp($a->getEntity()->getName(), $b->getEntity()->getName() );
                }
            );
        }

        if($orderByOrder=="desc"){
            $res=array_reverse($res);
        }

        if ($limit) {
            $res = array_slice($res, $limit*$page, $limit);
        }
        return $res;
    }

    private function buildEvents($alerts, $from, $until, $orderBy="score", bool $trackAlerts = true){
        // sort alerts by time
        // usort($alerts, ["App\Outages\OutagesEventsService","cmpAlert"]);

        # EVENT: "location" "start" "duration" "uncertainty" "status" "fraction" "score" "location_name" "overlaps_window" "method"

        $events = []; // events[fqid] -> [complete events]
        $curEvents = []; // curEvents[fqid] -> ongoing event

        foreach ($alerts as &$a) {
            $this->processAlertIntoEventMap($a, $from, $until, $events, $curEvents, $trackAlerts);
        }

        $this->finalizeOpenEvents($until, $events, $curEvents);

        // remove event keys with empty list of events
        return array_filter($events);
    }

    private function processAlertIntoEventMap($a, $from, $until, array &$events, array &$curEvents, bool $trackAlerts): void
    {
        $fqid = $a->getFqid();
        $aId = $fqid . $a->getMetaType() . $a->getMetaCode(); // event identifier
        $level = $a->getLevel();
        $time = $a->getTime();
        $drop = (abs($a->getHistoryValue() -
                    $a->getValue()) /
                max($a->getHistoryValue(), $a->getValue())) * 100;
        $method = $a->getMethod();
        $source = $a->getDatasource();

        // are we tracking any events for this ID?
        if (!array_key_exists($aId, $events)) {
            $events[$aId] = [];
            $curEvents[$aId] = null;
        }
        $cE = $curEvents[$aId];

        if ($cE) {
            // we have an ongoing event for this ID, update it
            // two cases:
            // - normal alert => update score and finish event
            // - !normal alert => update score only

            // update the score based on the prevDrop and prevTime
            $interAlertMins = ($time - $cE['prevTime']) / 60;
            $cE['score'] += $cE['prevDrop'] * $interAlertMins;
            $cE['prevTime'] = $time;
            $cE['prevDrop'] = $drop;
            if ($trackAlerts) {
                $cE['alerts'][] = $a;
            }
            if ($cE['method'] !== $method) {
                $cE['method'] = 'multiple';
            }
            if ($cE['source'] !== $source) {
                $cE['source'] = 'overall';
            }
            $cE['datasource'] = $cE['source'];

            if ($level === "normal") {
                if ($time >= $from) {
                    $cE['until'] = $time;
                    $this->finalizeEvent($events, $aId, $cE);
                }
                $curEvents[$aId] = null;
            } else {
                $curEvents[$aId] = $cE;
            }
        } else {
            // this is the first alert for this event
            // we can't do anything with a normal-only event
            if ($level != "normal" && $time <= $until) {
                $curEvents[$aId] = [
                    'fqid' => $fqid,
                    'metaType' => $a->getMetaType(),
                    'metaCode' => $a->getMetaCode(),
                    'from' => $time,
                    'alerts' => $trackAlerts ? [$a] : [],
                    'method' => $method,
                    'source' => $a->getDatasource(),
                    'X-Overlaps-Window' => ($time < $from),
                    // until will be set at end
                    'score' => 0,

                    // temp values
                    'prevTime' => $time,
                    'prevDrop' => $drop,
                ];
            }
        }
    }

    private function finalizeOpenEvents($until, array &$events, array &$curEvents): void
    {
        // finish any ongoing events by pretending we got a normal at windowEnd
        foreach (array_keys($curEvents) as $aId) {
            $cE = $curEvents[$aId];
            if ($cE) {
                $interAlertMins = ($until - $cE['prevTime']) / 60;
                $cE['score'] += $cE['prevDrop'] * $interAlertMins;
                $cE['until'] = $until;
                $cE['X-Overlaps-Window'] = true;
                $this->finalizeEvent($events, $aId, $cE);
            }
        }
    }

    private function finalizeEvent(&$events, $aId, $cE) {
        unset($cE['prevTime'], $cE['prevDrop']);
        $events[$aId][] = $cE;
    }
}
