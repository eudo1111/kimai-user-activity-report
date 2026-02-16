<?php

namespace KimaiPlugin\UserActivityReportBundle\Form;

use App\Form\Type\MonthPickerType;
use App\Form\Type\ProjectType;
use App\Form\Type\ReportSumType;
use App\Form\Type\TeamType;
use App\Reporting\MonthlyUserList\MonthlyUserList;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Same as MonthlyUserListForm but with a "Time format" option (standard 1:30 vs decimal 1.5).
 * Cannot extend MonthlyUserListForm because it is final.
 */
final class MonthlyUserListFormWithDecimalOption extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('date', MonthPickerType::class, [
            'model_timezone' => $options['timezone'],
            'view_timezone' => $options['timezone'],
            'start_date' => $options['start_date'],
        ]);
        $builder->add('team', TeamType::class, [
            'multiple' => false,
            'required' => false,
            'width' => false,
        ]);
        $builder->add('project', ProjectType::class, [
            'multiple' => false,
            'required' => false,
            'width' => false,
        ]);
        $builder->add('sumType', ReportSumType::class);
        $builder->add('decimal', ChoiceType::class, [
            'choices' => [
                'report_user_activity.time_format_standard' => false,
                'report_user_activity.time_format_decimal' => true,
            ],
            'required' => true,
            'expanded' => true,
            'label' => 'report_user_activity.time_format',
            'translation_domain' => 'reporting',
        ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => MonthlyUserList::class,
            'timezone' => date_default_timezone_get(),
            'start_date' => new \DateTime(),
            'csrf_protection' => false,
            'method' => 'GET',
        ]);
    }
}
