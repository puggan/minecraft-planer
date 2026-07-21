<?php

namespace Puggan\MinecraftPlaner;

/**
 * @phpstan-import-type ConfigObject from McConfig
 * @phpstan-type PlanObject object{}
 */
class McPlan
{
    /**
     * @var \stdClass&ConfigObject
     */
    private \stdClass $config;
    private string $selectedPlan;

    public function __construct(string $projectDir, ?string $planName)
    {
        $this->config = McConfig::loadConfig($projectDir);
        $this->selectedPlan = $planName ?? $this->config->plan ?? 'main';
        $rawPlan = self::rawPlan($projectDir, $this->selectedPlan);
    }

    /**
     * @return \stdClass&PlanObject
     */
    public static function rawPlan(string $projectDir, string $planName): ?\stdClass
    {
        if (!is_file($projectDir . '/plans/' . $planName . '.json')) {
            return null;
        }
        /** @var \stdClass&PlanObject $rawPlan */
        $rawPlan = json_decode(
            file_get_contents($projectDir . '/plans/' . $planName . '.json') ?: throw new \RuntimeException('empty plan-file'),
            flags: JSON_THROW_ON_ERROR
        );
        return $rawPlan;
    }

    public function checkout(string $newPlanName): void
    {
        $this->config->plan = $newPlanName;
    }
}