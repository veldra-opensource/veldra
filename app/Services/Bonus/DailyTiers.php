<?php

declare(strict_types=1);

namespace AtlasTorrent\Services\Bonus;

/**
 * Paliers dégressifs des points de seed gagnés dans une même journée.
 *
 * Le gain de seed est proportionnel au nombre de torrents partagés : sans
 * limite, un membre qui en seede des centaines gagne des centaines de fois plus
 * qu'un autre. Les paliers gardent la récompense mais l'amortissent : la part
 * déjà gagnée aujourd'hui compte au taux plein jusqu'à `fullLimit`, à
 * `halfRate` jusqu'à `halfLimit`, puis à `overRate`.
 *
 * Les seuils portent sur les points *bruts* (avant amortissement). Le registre,
 * lui, ne garde que les points crédités : `rawPosition()` retrouve où en est le
 * membre sur l'échelle brute, ce qui rend le résultat identique que le gain
 * arrive en une fois ou par petites synchronisations.
 *
 * Classe pure, sans accès aux données : l'appelant fournit le total du jour.
 */
final class DailyTiers
{
    private readonly float $fullLimit;
    private readonly float $halfLimit;
    private readonly float $halfRate;
    private readonly float $overRate;

    public function __construct(float $fullLimit, float $halfLimit, float $halfRate, float $overRate)
    {
        $this->fullLimit = max(0.0, $fullLimit);
        $this->halfLimit = max($this->fullLimit, $halfLimit);
        $this->halfRate = min(1.0, max(0.0, $halfRate));
        $this->overRate = min(1.0, max(0.0, $overRate));
    }

    /**
     * Points réellement crédités pour un gain brut.
     *
     * @param float $alreadyToday Points de seed déjà *crédités* aujourd'hui.
     * @param float $gain         Gain brut calculé pour la synchronisation.
     */
    public function apply(float $alreadyToday, float $gain): float
    {
        if ($gain <= 0.0) {
            return 0.0;
        }

        $start = $this->rawPosition(max(0.0, $alreadyToday));
        $end = $start + $gain;

        $credited = $this->overlap($start, $end, 0.0, $this->fullLimit)
            + $this->overlap($start, $end, $this->fullLimit, $this->halfLimit) * $this->halfRate
            + $this->overlap($start, $end, $this->halfLimit, INF) * $this->overRate;

        return round($credited, 2);
    }

    /**
     * Position brute correspondant à un total de points déjà crédités.
     *
     * Un taux nul rend les paliers suivants inatteignables : la position est
     * alors infinie et tout nouveau gain est amorti à zéro.
     */
    private function rawPosition(float $credited): float
    {
        $fullCapacity = $this->fullLimit;
        if ($credited <= $fullCapacity) {
            return $credited;
        }

        $halfCapacity = ($this->halfLimit - $this->fullLimit) * $this->halfRate;
        if ($credited <= $fullCapacity + $halfCapacity) {
            return $this->fullLimit + ($credited - $fullCapacity) / $this->halfRate;
        }

        if ($this->overRate <= 0.0) {
            return INF;
        }

        return $this->halfLimit + ($credited - $fullCapacity - $halfCapacity) / $this->overRate;
    }

    private function overlap(float $start, float $end, float $from, float $to): float
    {
        return max(0.0, min($end, $to) - max($start, $from));
    }
}
