<?php declare(strict_types=1);

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Admin settings (/settings). Works on a plain array, AppSettings stores it.
 */
class SettingsType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('smartFetchMinHours', IntegerType::class, [
                'label' => 'Mindestintervall (Stunden)',
                'help' => 'So oft wird auch das aktivste Profil höchstens abgerufen. Bei ScrapeCreators kostet jeder Abruf einen Credit: 3 Stunden = bis zu 8 Credits pro Profil und Tag.',
                'attr' => ['min' => 1, 'max' => 720],
                'constraints' => [new Assert\NotBlank(), new Assert\Range(min: 1, max: 720)],
            ])
            ->add('smartFetchMaxHours', IntegerType::class, [
                'label' => 'Höchstintervall (Stunden)',
                'help' => 'So selten wird ein stilles Profil abgerufen. 72 = alle drei Tage.',
                'attr' => ['min' => 1, 'max' => 720],
                'constraints' => [new Assert\NotBlank(), new Assert\Range(min: 1, max: 720)],
            ])
            ->add('smartFetchWindowDays', IntegerType::class, [
                'label' => 'Betrachtungszeitraum (Tage)',
                'help' => 'Über so viele Tage wird gezählt, wie oft ein Profil postet. Intervall = Zeitraum ÷ Beiträge.',
                'attr' => ['min' => 7, 'max' => 365],
                'constraints' => [new Assert\NotBlank(), new Assert\Range(min: 7, max: 365)],
            ])
            ->add('scrapeCreatorsPricePer1000', NumberType::class, [
                'label' => 'ScrapeCreators: Preis pro 1.000 Credits (USD)',
                'help' => 'Für die Kostenanzeige. 25.000 Credits für 47 $ = 1,88 $; 500.000 für 497 $ = 0,99 $.',
                'scale' => 4,
                'html5' => true,
                'attr' => ['min' => 0, 'step' => '0.01'],
                'constraints' => [new Assert\NotBlank(), new Assert\PositiveOrZero()],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'constraints' => [
                new Assert\Callback(static function (?array $data, ExecutionContextInterface $context): void {
                    if (($data['smartFetchMaxHours'] ?? 0) < ($data['smartFetchMinHours'] ?? 0)) {
                        $context->buildViolation('Das Höchstintervall darf nicht kleiner als das Mindestintervall sein.')
                            ->atPath('[smartFetchMaxHours]')
                            ->addViolation();
                    }
                }),
            ],
        ]);
    }
}
