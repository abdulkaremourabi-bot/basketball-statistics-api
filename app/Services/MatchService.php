<?php

namespace App\Services;

use App\Enums\PeriodType;
use App\Events\MatchUpdated;
use App\Models\MatchPeriod;
use App\Models\MatchRecord;
use InvalidArgumentException;

class MatchService
{
    public const QUARTER_DURATION = 600;
    public const OVERTIME_DURATION = 300;

    public function createMatch(array $data): MatchRecord
    {
        $match = MatchRecord::create([
            'type' => $data['type'],
            'team_id' => $data['team_id'],
            'opponent_name' => $data['opponent_name'],
            'team_score' => 0,
            'opponent_score' => 0,
            'status' => 'in_progress',
            'current_period' => 1,
            'is_paused' => false,
        ]);

        $this->createInitialPeriods($match);

        return $match->fresh();
    }

    private function createInitialPeriods(MatchRecord $match): void
    {
        $periodTypes = [PeriodType::Q1, PeriodType::Q2, PeriodType::Q3, PeriodType::Q4];

        foreach ($periodTypes as $index => $type) {
            MatchPeriod::create([
                'match_id' => $match->id,
                'period_number' => $index + 1,
                'type' => $type->value,
                'duration' => self::QUARTER_DURATION,
            ]);
        }
    }

    public function startMatch(MatchRecord $match): void
    {
        if ($match->status === 'completed') {
            throw new InvalidArgumentException('Cannot start a completed match.');
        }

        $firstPeriod = $match->periods()->orderBy('period_number')->first();
        if ($firstPeriod && ! $firstPeriod->started_at) {
            $firstPeriod->update(['started_at' => now()]);
        }

        $match->update([
            'status' => 'in_progress',
            'is_paused' => false,
        ]);

        MatchUpdated::dispatch($match->fresh());
    }

    public function togglePause(MatchRecord $match): bool
    {
        if ($match->status !== 'in_progress') {
            throw new InvalidArgumentException('Match is not in progress.');
        }

        $newPaused = ! $match->is_paused;
        $match->update(['is_paused' => $newPaused]);

        $fresh = $match->fresh();
        MatchUpdated::dispatch($fresh);

        return $newPaused;
    }

    public function getCurrentPeriod(MatchRecord $match): ?MatchPeriod
    {
        return $match->periods()
            ->where('period_number', $match->current_period)
            ->first();
    }

    public function endPeriod(MatchRecord $match): array
    {
        if ($match->status !== 'in_progress') {
            throw new InvalidArgumentException('Match is not in progress.');
        }

        $currentPeriod = $this->getCurrentPeriod($match);
        if ($currentPeriod && ! $currentPeriod->ended_at) {
            $currentPeriod->update(['ended_at' => now()]);
        }

        $isTied = $match->team_score === $match->opponent_score;
        $isLastRegulationOrOvertime = $match->current_period >= 4;

        if ($isLastRegulationOrOvertime) {
            if ($isTied) {
                $nextPeriodNumber = $match->current_period + 1;
                $overtimePeriod = MatchPeriod::create([
                    'match_id' => $match->id,
                    'period_number' => $nextPeriodNumber,
                    'type' => PeriodType::OT->value,
                    'duration' => self::OVERTIME_DURATION,
                    'started_at' => now(),
                ]);

                $match->update(['current_period' => $nextPeriodNumber, 'is_paused' => false]);
                MatchUpdated::dispatch($match->fresh());

                return [
                    'overtime_required' => true,
                    'period' => $overtimePeriod,
                ];
            }

            $match->update(['status' => 'completed', 'is_paused' => false]);
            MatchUpdated::dispatch($match->fresh());

            return [
                'match_ended' => true,
                'result' => $match->team_score > $match->opponent_score ? 'win' : 'loss',
            ];
        }

        $nextPeriod = $match->current_period + 1;
        $match->update(['current_period' => $nextPeriod, 'is_paused' => false]);

        $nextPeriodModel = $match->periods()
            ->where('period_number', $nextPeriod)
            ->first();

        if ($nextPeriodModel && ! $nextPeriodModel->started_at) {
            $nextPeriodModel->update(['started_at' => now()]);
        }

        MatchUpdated::dispatch($match->fresh());

        return [
            'period_ended' => true,
            'next_period' => $nextPeriodModel?->fresh(),
        ];
    }

    public function addOvertime(MatchRecord $match): MatchPeriod
    {
        if ($match->status !== 'in_progress') {
            throw new InvalidArgumentException('Match is not in progress.');
        }

        if ($match->team_score !== $match->opponent_score) {
            throw new InvalidArgumentException('Overtime can only be added when the score is tied.');
        }

        $currentPeriod = $this->getCurrentPeriod($match);
        if ($currentPeriod && ! $currentPeriod->ended_at) {
            $currentPeriod->update(['ended_at' => now()]);
        }

        $nextPeriodNumber = $match->current_period + 1;

        $overtimePeriod = MatchPeriod::create([
            'match_id' => $match->id,
            'period_number' => $nextPeriodNumber,
            'type' => PeriodType::OT->value,
            'duration' => self::OVERTIME_DURATION,
            'started_at' => now(),
        ]);

        $match->update(['current_period' => $nextPeriodNumber, 'is_paused' => false]);
        MatchUpdated::dispatch($match->fresh());

        return $overtimePeriod;
    }

    public function endMatch(MatchRecord $match): array
    {
        if ($match->status === 'completed') {
            throw new InvalidArgumentException('Match is already completed.');
        }

        $currentPeriod = $this->getCurrentPeriod($match);
        if ($currentPeriod && ! $currentPeriod->ended_at) {
            $currentPeriod->update(['ended_at' => now()]);
        }

        $match->update(['status' => 'completed', 'is_paused' => false]);
        MatchUpdated::dispatch($match->fresh());

        $fresh = $match->fresh();

        return [
            'match' => $fresh,
            'result' => $fresh->team_score > $fresh->opponent_score ? 'win' : ($fresh->team_score < $fresh->opponent_score ? 'loss' : 'draw'),
        ];
    }
}
