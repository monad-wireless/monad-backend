<?php

namespace App\Command;

use App\Access\AccessPassCode;
use App\Entity\AccessPass;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Create an event pass from the container (2026-12-09). The admin (People → Event passes) does
 * the same; this is the scripted path and the one that prints the QR URL to paste into a poster.
 *
 *   php bin/console app:access-pass:create --label="FIIT Open Day 2026" --cohort=dod-2026 \
 *       --from="2026-12-11 07:00" --to="2026-12-11 18:00" --max=300
 *
 * A time without an offset is read in MONAD_ADMIN_TIMEZONE (Europe/Bratislava), not in the
 * container's UTC, so the example above is 07:00 to 18:00 local time.
 */
#[AsCommand(name: 'app:access-pass:create', description: 'Create an event pass (guest login by QR) and print its QR URL')]
final class CreateAccessPassCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ValidatorInterface $validator,
        #[Autowire(env: 'MONAD_ADMIN_TIMEZONE')]
        private readonly string $timezone,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('label', null, InputOption::VALUE_REQUIRED, 'Shown to the visitor, e.g. "FIIT Open Day 2026"')
            ->addOption('cohort', null, InputOption::VALUE_REQUIRED, 'Copied onto every guest account, e.g. dod-2026')
            ->addOption('from', null, InputOption::VALUE_REQUIRED, 'Window start, e.g. "2026-12-11 07:00+01:00"')
            ->addOption('to', null, InputOption::VALUE_REQUIRED, 'Window end (exclusive)')
            ->addOption('max', null, InputOption::VALUE_REQUIRED, 'Cap on guest accounts (omit for no cap)')
            ->addOption('prefix', null, InputOption::VALUE_REQUIRED, 'Readable prefix of the code', 'event');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        foreach (['label', 'cohort', 'from', 'to'] as $required) {
            if (!is_string($input->getOption($required)) || $input->getOption($required) === '') {
                $io->error(sprintf('--%s is required.', $required));

                return Command::INVALID;
            }
        }
        try {
            $zone = new \DateTimeZone($this->timezone !== '' ? $this->timezone : 'UTC');
            $from = new \DateTimeImmutable((string) $input->getOption('from'), $zone);
            $to = new \DateTimeImmutable((string) $input->getOption('to'), $zone);
        } catch (\Exception $e) {
            $io->error('Cannot read --from or --to: ' . $e->getMessage());

            return Command::INVALID;
        }
        $max = $input->getOption('max');

        $pass = new AccessPass(
            AccessPassCode::generate((string) $input->getOption('prefix')),
            (string) $input->getOption('label'),
            (string) $input->getOption('cohort'),
            $from,
            $to,
            $max === null ? null : (int) $max,
        );
        $errors = $this->validator->validate($pass);
        if (count($errors) > 0) {
            foreach ($errors as $error) {
                $io->error(sprintf('%s: %s', $error->getPropertyPath(), $error->getMessage()));
            }

            return Command::INVALID;
        }
        $this->em->persist($pass);
        $this->em->flush();

        $io->success(sprintf('Pass "%s" created.', $pass->getLabel()));
        $io->definitionList(
            ['code' => $pass->getCode()],
            ['QR URL' => AccessPassCode::url($pass->getCode())],
            ['window' => $from->setTimezone($zone)->format(\DATE_ATOM) . ' to ' . $to->setTimezone($zone)->format(\DATE_ATOM)],
            ['accounts work until' => $pass->usableUntil()->setTimezone($zone)->format(\DATE_ATOM)],
            ['max guests' => $pass->getMaxAccounts() ?? 'no cap'],
        );

        return Command::SUCCESS;
    }
}
