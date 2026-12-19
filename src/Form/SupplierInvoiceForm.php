<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\SupplierInvoice;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\FileType;
use Symfony\Component\Form\Extension\Core\Type\NumberType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\Validator\Constraints as Assert;

final class SupplierInvoiceForm extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('supplier', TextType::class, [
                'label' => 'supplier_invoice.supplier',
                'constraints' => [new Assert\NotBlank()],
            ])
            ->add('invoiceNumber', TextType::class, [
                'label' => 'supplier_invoice.invoice_number',
                'constraints' => [new Assert\NotBlank()],
            ])
            ->add('issueDate', DateType::class, [
                'label' => 'supplier_invoice.issue_date',
                'widget' => 'single_text',
            ])
            ->add('dueDate', DateType::class, [
                'label' => 'supplier_invoice.due_date',
                'widget' => 'single_text',
                'required' => false,
            ])
            ->add('amountHt', NumberType::class, [
                'label' => 'supplier_invoice.amount_ht',
                'scale' => 2,
                'html5' => true,
                'attr' => ['step' => '0.01', 'min' => '0'],
            ])
            ->add('vatAmount', NumberType::class, [
                'label' => 'supplier_invoice.vat_amount',
                'scale' => 2,
                'html5' => true,
                'attr' => ['step' => '0.01', 'min' => '0'],
            ])
            ->add('currency', TextType::class, [
                'label' => 'supplier_invoice.currency',
                'attr' => ['maxlength' => 3],
            ])
            ->add('exchangeRateToMad', NumberType::class, [
                'label' => 'supplier_invoice.exchange_rate_to_mad',
                'required' => false,
                'scale' => 6,
                'html5' => true,
                'attr' => ['step' => '0.000001', 'min' => '0.000001'],
            ])
            ->add('paidAmount', NumberType::class, [
                'label' => 'supplier_invoice.paid_amount',
                'scale' => 2,
                'html5' => true,
                'attr' => ['step' => '0.01', 'min' => '0'],
            ])
            ->add('paidAt', DateType::class, [
                'label' => 'supplier_invoice.paid_at',
                'widget' => 'single_text',
                'required' => false,
            ])
            ->add('attachment', FileType::class, [
                'label' => 'supplier_invoice.attachment',
                'mapped' => false,
                'required' => false,
                'constraints' => [new Assert\File(maxSize: '10M', mimeTypes: ['application/pdf'])],
            ])
            ->add('notes', TextareaType::class, [
                'label' => 'supplier_invoice.notes',
                'required' => false,
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => SupplierInvoice::class]);
    }
}
