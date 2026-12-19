<?php

namespace App\Form;

use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class SettingsForm extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('taxImpotRate', NumberType::class, [
                'label' => 'settings.tax_rate',
                'required' => true,
                'scale' => 2,
                'html5' => true,
                'attr' => ['step' => '0.01'],
            ])
            ->add('activityStartDate', DateType::class, [
                'label' => 'settings.activity_start_date',
                'widget' => 'single_text',
                'required' => true,
            ])
            ->add('overdueDays', IntegerType::class, [
                'label' => 'settings.overdue_days',
                'required' => true,
                'attr' => ['min' => 1],
            ]);

        if ($options['sarl_mode']) {
            $builder->add('defaultExchangeRateToMad', NumberType::class, [
                'label' => 'settings.default_exchange_rate_to_mad',
                'required' => true,
                'scale' => 6,
                'html5' => true,
                'attr' => ['step' => '0.000001', 'min' => '0.000001'],
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => null,
            'sarl_mode' => false,
        ]);
        $resolver->setAllowedTypes('sarl_mode', 'bool');
    }
}
