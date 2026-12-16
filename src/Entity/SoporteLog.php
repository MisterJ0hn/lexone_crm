<?php

namespace App\Entity;

use App\Repository\SoporteLogRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * Traza de cada llamado a la api de soporte (api-soporte.codifica.cl), para poder
 * revisar exactamente que se envio y que respondio sin depender del panel de osTicket.
 */
#[ORM\Entity(repositoryClass: SoporteLogRepository::class)]
class SoporteLog
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private $id;

    #[ORM\ManyToOne(targetEntity: Usuario::class)]
    private $usuario;

    #[ORM\Column(type: 'datetime')]
    private $fechaRegistro;

    #[ORM\Column(type: 'string', length: 10, nullable: true)]
    private $metodo;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private $ruta;

    #[ORM\Column(type: 'text', nullable: true, columnDefinition: 'LONGTEXT')]
    private $request;

    #[ORM\Column(type: 'text', nullable: true, columnDefinition: 'LONGTEXT')]
    private $response;

    #[ORM\Column(type: 'integer', nullable: true)]
    private $codigoHttp;

    #[ORM\Column(type: 'boolean', nullable: true)]
    private $exito;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getUsuario(): ?Usuario
    {
        return $this->usuario;
    }

    public function setUsuario(?Usuario $usuario): self
    {
        $this->usuario = $usuario;

        return $this;
    }

    public function getFechaRegistro(): ?\DateTimeInterface
    {
        return $this->fechaRegistro;
    }

    public function setFechaRegistro(\DateTimeInterface $fechaRegistro): self
    {
        $this->fechaRegistro = $fechaRegistro;

        return $this;
    }

    public function getMetodo(): ?string
    {
        return $this->metodo;
    }

    public function setMetodo(?string $metodo): self
    {
        $this->metodo = $metodo;

        return $this;
    }

    public function getRuta(): ?string
    {
        return $this->ruta;
    }

    public function setRuta(?string $ruta): self
    {
        $this->ruta = $ruta;

        return $this;
    }

    public function getRequest(): ?string
    {
        return $this->request;
    }

    public function setRequest(?string $request): self
    {
        $this->request = $request;

        return $this;
    }

    public function getResponse(): ?string
    {
        return $this->response;
    }

    public function setResponse(?string $response): self
    {
        $this->response = $response;

        return $this;
    }

    public function getCodigoHttp(): ?int
    {
        return $this->codigoHttp;
    }

    public function setCodigoHttp(?int $codigoHttp): self
    {
        $this->codigoHttp = $codigoHttp;

        return $this;
    }

    public function getExito(): ?bool
    {
        return $this->exito;
    }

    public function setExito(?bool $exito): self
    {
        $this->exito = $exito;

        return $this;
    }
}
