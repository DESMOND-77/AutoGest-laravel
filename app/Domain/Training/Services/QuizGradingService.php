<?php

namespace App\Domain\Training\Services;

use App\Domain\Students\Models\Student;
use App\Domain\Training\Models\QuizAttempt;
use App\Domain\Training\Models\QuizQuestion;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The only place a quiz attempt is ever scored. Correctness is always
 * resolved server-side from QuizOption::is_correct - the request only ever
 * supplies which option id the student picked, never whether it was right.
 * This closes the legacy Code Rousseau bug: the old quiz sent the correct
 * answers to the browser and revalidated the score against whatever the
 * client sent back, so a technically-minded student could fabricate a
 * perfect score.
 */
class QuizGradingService
{
    /** Grade exactly the questions issued to this student, once. */
    public function gradeIssued(Student $student, QuizAttempt $attempt, array $answers): QuizAttempt
    {
        return DB::transaction(function () use ($student, $attempt, $answers) {
            $attempt = QuizAttempt::query()->where('student_id', $student->id)
                ->whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            if ($attempt->completed_at !== null || empty($attempt->issued_question_ids)) {
                throw ValidationException::withMessages(['attempt_id' => 'Cette série est déjà terminée ou invalide.']);
            }

            $issued = array_map('intval', $attempt->issued_question_ids);
            foreach (array_keys($answers) as $questionId) {
                if (! ctype_digit((string) $questionId)) {
                    throw ValidationException::withMessages(['answers' => 'Identifiant de question invalide.']);
                }
            }
            $submitted = array_map('intval', array_keys($answers));
            sort($issued);
            sort($submitted);
            if ($issued !== $submitted) {
                throw ValidationException::withMessages(['answers' => 'Répondez à toutes les questions de cette série.']);
            }

            $questions = QuizQuestion::query()->where('structure_id', $student->structure_id)
                ->whereIn('id', $issued)->with('options')->get()->keyBy('id');
            if ($questions->count() !== count($issued)) {
                throw ValidationException::withMessages(['answers' => 'Cette série a changé. Veuillez recommencer.']);
            }

            $score = 0;
            foreach ($answers as $questionId => $optionId) {
                $option = $questions->get((int) $questionId)?->options->firstWhere('id', (int) $optionId);
                if (! $option) {
                    throw ValidationException::withMessages(['answers' => 'Une réponse ne correspond pas à sa question.']);
                }
                $score += (int) $option->is_correct;
                $attempt->answers()->create(['question_id' => (int) $questionId, 'option_id' => (int) $optionId]);
            }
            $attempt->update(['score' => $score, 'total_questions' => count($issued), 'completed_at' => now()]);

            return $attempt;
        });
    }

    /**
     * @param  array<int, int>  $answers  [question_id => option_id]
     */
    public function grade(Student $student, array $answers): QuizAttempt
    {
        return DB::transaction(function () use ($student, $answers) {
            $questions = QuizQuestion::query()
                ->whereIn('id', array_keys($answers))
                ->where('structure_id', $student->structure_id)
                ->with('options')
                ->get()
                ->keyBy('id');

            $attempt = QuizAttempt::query()->create([
                'structure_id' => $student->structure_id,
                'student_id' => $student->id,
                'score' => 0,
                'total_questions' => count($questions),
                'completed_at' => now(),
            ]);

            $score = 0;

            foreach ($answers as $questionId => $optionId) {
                $question = $questions->get($questionId);

                if (! $question) {
                    continue;
                }

                $option = $question->options->firstWhere('id', $optionId);

                if (! $option) {
                    continue;
                }

                if ($option->is_correct) {
                    $score++;
                }

                $attempt->answers()->create([
                    'question_id' => $questionId,
                    'option_id' => $optionId,
                ]);
            }

            $attempt->update(['score' => $score]);

            return $attempt;
        });
    }
}
