<?php

namespace App\Form;

use App\Entity\Vencimiento;
use App\Repository\VencimientoColorRepository;
use App\Repository\VencimientoIconoRepository;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

class VencimientoType extends AbstractType
{
    public function __construct(
        private readonly VencimientoColorRepository $colorRepository,
        private readonly VencimientoIconoRepository $iconoRepository,
    ) {
    }

    public function buildForm(FormBuilderInterface $builder, array $options)
    {
        /** @var Vencimiento|null $vencimiento */
        $vencimiento = $builder->getData();

        // El valor que se graba en vencimiento.color / vencimiento.icono es el color (#hex) y la clase del icono.
        $colores = [];
        foreach ($this->colorRepository->findBy([], ['nombre' => 'ASC']) as $c) {
            $colores[$c->getNombre()] = strtolower($c->getColor());
        }
        $iconos = [];
        foreach ($this->iconoRepository->findBy([], ['nombre' => 'ASC']) as $i) {
            $iconos[$i->getNombre()] = $i->getIcono();
        }

        // Si el registro tiene un valor que ya no está en el catálogo, se conserva como opción para no perderlo al editar.
        if ($vencimiento && $vencimiento->getColor() && !in_array($vencimiento->getColor(), $colores, true)) {
            $colores[$vencimiento->getColor()] = $vencimiento->getColor();
        }
        if ($vencimiento && $vencimiento->getIcono() && !in_array($vencimiento->getIcono(), $iconos, true)) {
            $iconos[$vencimiento->getIcono()] = $vencimiento->getIcono();
        }

        $builder
            ->add('valMin')
            ->add('valMax')
            ->add('color', ChoiceType::class, [
                'choices' => $colores,
                'placeholder' => 'Seleccione un color',
                'choice_attr' => fn ($valor) => ['data-color' => $valor],
                'attr' => ['class' => 'form-control js-vencimiento-color'],
            ])
            ->add('icono', ChoiceType::class, [
                'choices' => $iconos,
                'placeholder' => 'Seleccione un icono',
                'attr' => ['class' => 'form-control js-vencimiento-icono'],
            ])
        ;
    }

    public function configureOptions(OptionsResolver $resolver)
    {
        $resolver->setDefaults([
            'data_class' => Vencimiento::class,
        ]);
    }
}
