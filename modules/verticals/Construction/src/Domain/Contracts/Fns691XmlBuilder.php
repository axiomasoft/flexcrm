<?php

declare(strict_types=1);

namespace FlexCrm\Verticals\Construction\Domain\Contracts;

use FlexCrm\Verticals\Construction\Domain\Entities\ConstructionSite;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Act;
use FlexCrm\Verticals\Construction\Domain\Entities\Ks2Line;

/**
 * Formalized FNS Order ED-7-26/691@ XML generator for KS-2 EDO dispatch (strictly zero float).
 */
interface Fns691XmlBuilder
{
    /**
     * @param list<Ks2Line> $lines
     * @param array{
     *   seller_inn: string,
     *   seller_kpp: string|null,
     *   seller_name: string,
     *   buyer_inn: string,
     *   buyer_kpp: string|null,
     *   buyer_name: string,
     *   edo_sender_id: string,
     *   edo_receiver_id: string,
     *   file_id?: string|null
     * } $parties
     */
    #[\NoDiscard]
    public function buildXml(Ks2Act $act, array $lines, ConstructionSite $site, array $parties): string;
}
