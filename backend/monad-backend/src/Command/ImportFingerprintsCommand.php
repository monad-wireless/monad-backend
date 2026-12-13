<?php

declare(strict_types=1);

namespace App\Command;

use App\Quest\Live\Guidance\Fingerprints;
use App\Quest\Live\Signal\FingerprintStore;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Seed the radio hunt's stored stops from a study export.
 *
 * The file is `monad-live/fingerprint-seed/v1` JSON, written by monad-knowledge study
 * `2026-12-11-open-day-radio-hunt` (`fingerprint_seed.py`): `{schema, floor, stops: [{target,
 * medians: {node: dBm}, recorded_at}]}`. The import REPLACES every seed row of that floor and leaves
 * the live rows alone, so running it twice gives the same table.
 *
 * DRY RUN BY DEFAULT. Without --apply it reports what it would write.
 */
#[AsCommand(
    name: 'app:live:fingerprints:import',
    description: 'Replace a floor\'s seed fingerprints from a study export (dry run unless --apply).',
)]
final class ImportFingerprintsCommand extends Command
{
    public const SCHEMA = 'monad-live/fingerprint-seed/v1';

    public function __construct(private readonly FingerprintStore $store)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('file', InputArgument::REQUIRED, 'Path to the seed JSON');
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Write the rows; without it nothing is written');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $path = (string) $input->getArgument('file');
        $raw = is_file($path) ? file_get_contents($path) : false;
        if ($raw === false) {
            $io->error(sprintf('Cannot read %s', $path));

            return Command::FAILURE;
        }
        $doc = json_decode($raw, true);
        if (!is_array($doc) || ($doc['schema'] ?? null) !== self::SCHEMA || !is_string($doc['floor'] ?? null) || !is_array($doc['stops'] ?? null)) {
            $io->error(sprintf('Not a %s file (needs schema, floor, stops)', self::SCHEMA));

            return Command::FAILURE;
        }

        $stops = [];
        $dropped = 0;
        foreach ($doc['stops'] as $i => $stop) {
            $medians = [];
            foreach ((array) ($stop['medians'] ?? []) as $node => $dbm) {
                if (is_numeric($dbm)) {
                    $medians[strtolower((string) $node)] = (float) $dbm;
                }
            }
            $at = is_string($stop['recorded_at'] ?? null) ? strtotime($stop['recorded_at']) : false;
            if (!is_string($stop['target'] ?? null) || $at === false || count($medians) < Fingerprints::MIN_COMMON_NODES) {
                ++$dropped;
                $io->warning(sprintf('stop %s dropped: needs target, recorded_at and at least %d nodes', $i, Fingerprints::MIN_COMMON_NODES));
                continue;
            }
            $stops[] = ['target' => strtolower($stop['target']), 'medians' => $medians, 'at' => (float) $at];
        }

        $io->text(sprintf('Floor %s: %d stops at %d cards, %d dropped.', $doc['floor'], count($stops), count(array_unique(array_column($stops, 'target'))), $dropped));
        if (!$input->getOption('apply')) {
            $io->note('Dry run. Add --apply to replace this floor\'s seed rows.');

            return Command::SUCCESS;
        }
        $written = $this->store->replaceSeeds($doc['floor'], $stops);
        $io->success(sprintf('Replaced the seed rows of %s with %d stops.', $doc['floor'], $written));

        return Command::SUCCESS;
    }
}
