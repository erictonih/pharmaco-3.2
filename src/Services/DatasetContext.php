<?php
declare(strict_types=1);
namespace Pharmaco\Services;

/**
 * Contexte d'analyse : jeu de données complet + jeu filtré + filtres validés + éventuelle erreur de lecture.
 * Remplace le tableau associatif retourné par ServiceFactory::context().
 */
final class DatasetContext
{
    public function __construct(
        public readonly ?MpoxDataset $full = null,
        public readonly ?MpoxDataset $ds = null,
        public readonly array $filters = [],
        public readonly array $regions = [],
        public readonly ?string $error = null,
    ) {}
}
