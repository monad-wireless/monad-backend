<?php

namespace App\Controller\Admin;

use App\Access\AccessPassCode;
use App\Entity\AccessPass;
use App\Repository\AccessPassRepository;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Writer\SvgWriter;
use EasyCorp\Bundle\EasyAdminBundle\Attribute\AdminRoute;
use EasyCorp\Bundle\EasyAdminBundle\Config\Action;
use EasyCorp\Bundle\EasyAdminBundle\Config\Actions;
use EasyCorp\Bundle\EasyAdminBundle\Config\Crud;
use EasyCorp\Bundle\EasyAdminBundle\Context\AdminContext;
use EasyCorp\Bundle\EasyAdminBundle\Controller\AbstractCrudController;
use EasyCorp\Bundle\EasyAdminBundle\Field\DateTimeField;
use EasyCorp\Bundle\EasyAdminBundle\Field\IntegerField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextareaField;
use EasyCorp\Bundle\EasyAdminBundle\Field\TextField;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;

/**
 * Event passes (2026-12-09): the printed QR that lets visitors in as anonymous guests.
 *
 * Create one per event. `code` is generated and is the secret in the QR; "QR to print" renders it.
 * DELETE IS DISABLED: `users.access_pass_id` is the provenance of every guest a pass minted. To
 * stop a pass, set "Revoked at" (every guest of it is refused at once) or move "Valid to".
 */
class AccessPassCrudController extends AbstractCrudController
{
    public function __construct(
        private readonly AccessPassRepository $passes,
        #[Autowire(env: 'MONAD_ADMIN_TIMEZONE')]
        private readonly string $timezone,
    ) {
    }

    /**
     * The operator types and reads Bratislava wall time; the entity holds instants in the PHP
     * default zone (UTC in the container), as `NotificationComposeType` does for its schedule.
     */
    private function clock(DateTimeField $field): DateTimeField
    {
        $tz = $this->timezone !== '' ? $this->timezone : 'UTC';

        return $field
            ->setTimezone($tz)
            ->setFormTypeOptions([
                'input' => 'datetime_immutable',
                'model_timezone' => date_default_timezone_get(),
                'view_timezone' => $tz,
            ]);
    }

    public static function getEntityFqcn(): string
    {
        return AccessPass::class;
    }

    /** The entity has no empty constructor: a new pass starts with a fresh code and a one-day window. */
    public function createEntity(string $entityFqcn): AccessPass
    {
        $from = new \DateTimeImmutable('today');

        return new AccessPass(AccessPassCode::generate('event'), '', '', $from, $from->modify('+1 day'));
    }

    public function configureCrud(Crud $crud): Crud
    {
        return $crud
            ->setEntityLabelInSingular('Access pass')
            ->setEntityLabelInPlural('Access Passes')
            ->setDefaultSort(['validFrom' => 'DESC'])
            ->setSearchFields(['label', 'cohort', 'code'])
            ->setHelp(
                'index',
                'A pass is what an event QR stands for. A visitor scans it in the app, confirms 16+ and the consent, '
                .'and gets an anonymous guest account that works only while the pass is open. Guests are on People → Guests.'
            )
            ->setHelp(
                'edit',
                'Changing `code` makes every printed QR of this pass useless. Revoking or ending a pass refuses '
                .'every guest of it at once; nothing is deleted.'
            );
    }

    public function configureActions(Actions $actions): Actions
    {
        $qr = Action::new('qr', 'QR to print')->linkToCrudAction('qr');

        return $actions
            ->disable(Action::DELETE)
            ->add(Crud::PAGE_INDEX, $qr)
            ->add(Crud::PAGE_DETAIL, $qr)
            ->add(Crud::PAGE_INDEX, Action::DETAIL);
    }

    public function configureFields(string $pageName): iterable
    {
        yield TextField::new('label')
            ->setHelp('Shown to the visitor before joining, e.g. "FIIT Open Day 2026".');
        yield TextField::new('cohort')
            ->setHelp('Copied onto every guest account (users.cohort), e.g. dod-2026. Lowercase, max 16.');
        yield $this->clock(DateTimeField::new('validFrom')->setLabel('Valid from'));
        yield $this->clock(DateTimeField::new('validTo')->setLabel('Valid to'))
            ->setHelp('New guests can join until this instant. Their accounts keep working 6 h longer, so uploads finish.');
        yield IntegerField::new('maxAccounts')->setLabel('Max guests')
            ->setHelp('Empty = no cap.');
        yield TextField::new('id', 'Guests so far')
            ->formatValue(fn ($value, ?AccessPass $pass) => $pass === null ? '0' : (string) $this->passes->countAccounts($pass))
            ->hideOnForm();
        yield TextField::new('code')
            ->setHelp('Generated. It is the secret inside the QR. 8 to 64 of a-z, 0-9 and dashes.')
            ->hideOnIndex();
        yield $this->clock(DateTimeField::new('revokedAt')->setLabel('Revoked at'))
            ->setHelp('Set to stop the pass at once.')
            ->hideWhenCreating();
        yield TextareaField::new('note')->hideOnIndex();
        yield DateTimeField::new('createdAt')->onlyOnDetail();
    }

    /**
     * A printable page: the QR (error correction H, as on the lab markers), the URL under it and
     * the label. The QR holds `https://monad.dubec.dev/p/<code>`; the app reads the code from it.
     */
    #[AdminRoute(path: '/{entityId}/qr', name: 'qr')]
    public function qr(AdminContext $context): Response
    {
        $pass = $context->getEntity()->getInstance();
        if (!$pass instanceof AccessPass) {
            throw $this->createNotFoundException();
        }
        $url = AccessPassCode::url($pass->getCode());
        $svg = (new Builder(
            writer: new SvgWriter(),
            data: $url,
            errorCorrectionLevel: ErrorCorrectionLevel::High,
            size: 640,
            margin: 16,
        ))->build()->getString();

        $html = sprintf(
            '<!doctype html><meta charset="utf-8"><title>%1$s</title>'
            .'<style>body{font-family:system-ui,sans-serif;text-align:center;margin:24px}svg{width:min(90vw,640px);height:auto}code{font-size:14px}</style>'
            .'<h1>%1$s</h1>%2$s<p><code>%3$s</code></p><p>Open the MonadCount app and choose "Join an event", then scan this code.</p>',
            htmlspecialchars($pass->getLabel(), ENT_QUOTES),
            preg_replace('/^<\?xml[^>]*>\s*/', '', $svg),
            htmlspecialchars($url, ENT_QUOTES),
        );

        return new Response($html, Response::HTTP_OK, [
            'Content-Type' => 'text/html; charset=utf-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
