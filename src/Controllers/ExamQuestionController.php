<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Database;
use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;

final class ExamQuestionController extends BaseController
{
    private function formatQuestion(array $q): array
    {
        return [
            'id' => (int) $q['id'],
            'exam_id' => (int) $q['exam_id'],
            'question_no' => (int) $q['question_no'],
            'prompt_text' => $q['prompt_text'] ?? null,
            'hizb_ref' => $q['hizb_ref'] !== null ? (float) $q['hizb_ref'] : null,
            'surah_ref' => $q['surah_ref'] !== null ? (int) $q['surah_ref'] : null,
            'ayah_from' => $q['ayah_from'] !== null ? (int) $q['ayah_from'] : null,
            'ayah_to' => $q['ayah_to'] !== null ? (int) $q['ayah_to'] : null,
            'sort_order' => (int) $q['sort_order'],
            'model_type' => $q['model_type'] ?? 'single',
            'score' => $q['score'] !== null ? (float) $q['score'] : null,
            'max_score' => isset($q['max_score']) ? (float) $q['max_score'] : 20.0,
            'notes' => $q['notes'] ?? null,
            'thumn_ref' => isset($q['thumn_ref']) && $q['thumn_ref'] !== null ? (int) $q['thumn_ref'] : null,
        ];
    }

    /** Load the exam plus its pupil so every action can enforce the same scope. */
    private function examContext(int $examId): array|Response
    {
        $exam = Database::fetchOne('SELECT id, student_id FROM `exams` WHERE id = :id', ['id' => $examId]);
        if (!$exam) {
            return $this->fail('Exam not found.', 404);
        }
        $student = Database::fetchOne(
            'SELECT id, user_id, center_id FROM `students` WHERE id = :id',
            ['id' => (int) $exam['student_id']],
        );
        if (!$student) {
            return $this->fail('Exam not found.', 404);
        }

        return ['exam' => $exam, 'student' => $student];
    }

    private function recomputeExamAvg(int $examId): void
    {
        $avg = Database::fetchValue("
            SELECT ROUND(SUM(score), 2)
            FROM `exam_questions`
            WHERE exam_id = :eid AND score IS NOT NULL
        ", ['eid' => $examId]);

        Database::update('exams', ['overall_avg' => $avg !== null ? (float) $avg : null], 'id = :id', ['id' => $examId]);
    }

    public function bulk(Request $request, array $params): Response
    {
        $this->authorizeRole($request, ['admin', 'supervisor', 'teacher']);
        $examId = (int) ($params['exam'] ?? $params['id'] ?? 0);
        $ctx = $this->examContext($examId);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if (!$this->canManageCenterRecord(
            $request,
            $ctx['student']['center_id'] !== null ? (int) $ctx['student']['center_id'] : null,
            ['supervisor', 'teacher'],
        )) {
            return $this->forbidden('You cannot manage this exam.');
        }

        $questions = (array) $request->input('questions');
        if (empty($questions)) {
            return $this->fail('Questions array is required.', 422);
        }

        $created = [];
        Database::transaction(function () use ($examId, $questions, &$created) {
            foreach ($questions as $row) {
                $qNo = (int) ($row['question_no'] ?? 1);
                $qid = Database::insert('exam_questions', [
                    'exam_id' => $examId,
                    'question_no' => $qNo,
                    'prompt_text' => $row['prompt_text'] ?? null,
                    'hizb_ref' => $row['hizb_ref'] ?? null,
                    'surah_ref' => $row['surah_ref'] ?? null,
                    'ayah_from' => $row['ayah_from'] ?? null,
                    'ayah_to' => $row['ayah_to'] ?? null,
                    'sort_order' => $row['sort_order'] ?? $qNo,
                    'model_type' => $row['model_type'] ?? 'single',
                    'score' => isset($row['score']) ? (float) $row['score'] : null,
                    'notes' => $row['notes'] ?? null,
                    'thumn_ref' => $row['thumn_ref'] ?? null,
                ]);

                $fresh = Database::fetchOne("SELECT * FROM `exam_questions` WHERE id = :id", ['id' => $qid]);
                $created[] = $this->formatQuestion($fresh);
            }

            $this->recomputeExamAvg($examId);
        });

        return $this->created($created);
    }

    public function reweight(Request $request, array $params): Response
    {
        $this->authorizeRole($request, ['admin', 'supervisor', 'teacher']);
        $examId = (int) ($params['exam'] ?? $params['id'] ?? 0);
        $ctx = $this->examContext($examId);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if (!$this->canManageCenterRecord(
            $request,
            $ctx['student']['center_id'] !== null ? (int) $ctx['student']['center_id'] : null,
            ['supervisor', 'teacher'],
        )) {
            return $this->forbidden('You cannot manage this exam.');
        }

        $weights = (array) $request->input('weights');
        if (empty($weights)) {
            return $this->fail('Weights array is required.', 422);
        }

        $ids = [];
        foreach ($weights as $weight) {
            $qid = (int) ($weight['id'] ?? 0);
            $maxScore = $weight['max_score'] ?? null;
            if ($qid <= 0 || !is_numeric($maxScore) || (float) $maxScore < 0 || (float) $maxScore > 20) {
                return $this->fail('Every weight must reference a valid question and carry a valid max score.', 422);
            }
            $ids[] = $qid;
        }
        $ids = array_values(array_unique($ids));
        if (count($ids) !== count($weights)) {
            return $this->fail('Weight rows must be unique.', 422);
        }

        // ids are integers by construction; implode only ever emits digits.
        $idList = implode(',', array_map('intval', $ids));
        $existing = Database::fetchAll("SELECT id, score FROM `exam_questions` WHERE exam_id = :eid AND id IN ({$idList})", ['eid' => $examId]);

        if (count($existing) !== count($ids)) {
            return $this->fail('Every weight must belong to this exam.', 422, ['code' => 'WEIGHTS_FOREIGN']);
        }

        $existingById = [];
        foreach ($existing as $e) {
            $existingById[(int) $e['id']] = $e;
        }

        $totalWeight = 0.0;
        foreach ($weights as $w) {
            $maxScore = (float) $w['max_score'];
            $totalWeight += $maxScore;
            $qid = (int) $w['id'];
            $currentScore = $existingById[$qid]['score'] !== null ? (float) $existingById[$qid]['score'] : null;

            if ($currentScore !== null && $currentScore > $maxScore) {
                return $this->fail('A recorded score exceeds its new weight.', 422, ['code' => 'SCORE_OVER_MAX']);
            }
        }

        if (abs($totalWeight - 20.0) > 0.01) {
            return $this->fail('Weights must total 20', 422, ['code' => 'WEIGHTS_TOTAL']);
        }

        Database::transaction(function () use ($weights, $examId) {
            foreach ($weights as $w) {
                $rowUpdate = ['max_score' => (float) $w['max_score']];
                if (array_key_exists('sort_order', $w)) {
                    $rowUpdate['sort_order'] = (int) $w['sort_order'];
                }
                Database::update('exam_questions', $rowUpdate, 'id = :id', ['id' => (int) $w['id']]);
            }
            $this->recomputeExamAvg($examId);
        });

        $questions = Database::fetchAll("SELECT * FROM `exam_questions` WHERE exam_id = :eid ORDER BY sort_order ASC", ['eid' => $examId]);
        return $this->ok(array_map([$this, 'formatQuestion'], $questions));
    }

    public function show(Request $request, array $params): Response
    {
        $id = (int) ($params['id'] ?? $params['examQuestion'] ?? 0);
        $q = Database::fetchOne("SELECT * FROM `exam_questions` WHERE id = :id", ['id' => $id]);
        if (!$q) {
            return $this->fail('Exam question not found.', 404);
        }
        $ctx = $this->examContext((int) $q['exam_id']);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if (!$this->canAccessStudent(
            $request,
            $ctx['student']['user_id'] !== null ? (int) $ctx['student']['user_id'] : null,
            $ctx['student']['center_id'] !== null ? (int) $ctx['student']['center_id'] : null,
        )) {
            return $this->forbidden('You cannot access this exam question.');
        }

        return $this->ok($this->formatQuestion($q));
    }

    public function update(Request $request, array $params): Response
    {
        $this->authorizeRole($request, ['admin', 'supervisor', 'teacher']);
        $id = (int) ($params['id'] ?? $params['examQuestion'] ?? 0);
        $q = Database::fetchOne("SELECT * FROM `exam_questions` WHERE id = :id", ['id' => $id]);
        if (!$q) {
            return $this->fail('Exam question not found.', 404);
        }
        $ctx = $this->examContext((int) $q['exam_id']);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if (!$this->canManageCenterRecord(
            $request,
            $ctx['student']['center_id'] !== null ? (int) $ctx['student']['center_id'] : null,
            ['supervisor', 'teacher'],
        )) {
            return $this->forbidden('You cannot edit this exam question.');
        }

        $input = $request->all();
        $fields = [
            'prompt_text', 'hizb_ref', 'surah_ref', 'ayah_from', 'ayah_to',
            'sort_order', 'model_type', 'score', 'notes', 'thumn_ref'
        ];

        $update = [];
        foreach ($fields as $f) {
            if (array_key_exists($f, $input)) {
                $update[$f] = $input[$f];
            }
        }

        Database::transaction(function () use ($id, $update, $q) {
            if (!empty($update)) {
                Database::update('exam_questions', $update, 'id = :id', ['id' => $id]);
            }
            $this->recomputeExamAvg((int) $q['exam_id']);
        });

        $fresh = Database::fetchOne("SELECT * FROM `exam_questions` WHERE id = :id", ['id' => $id]);
        return $this->ok($this->formatQuestion($fresh));
    }

    public function destroy(Request $request, array $params): Response
    {
        $this->authorizeRole($request, ['admin', 'supervisor', 'teacher']);
        $id = (int) ($params['id'] ?? $params['examQuestion'] ?? 0);
        $q = Database::fetchOne("SELECT * FROM `exam_questions` WHERE id = :id", ['id' => $id]);
        if (!$q) {
            return $this->fail('Exam question not found.', 404);
        }
        $ctx = $this->examContext((int) $q['exam_id']);
        if ($ctx instanceof Response) {
            return $ctx;
        }
        if (!$this->canManageCenterRecord(
            $request,
            $ctx['student']['center_id'] !== null ? (int) $ctx['student']['center_id'] : null,
            ['supervisor', 'teacher'],
        )) {
            return $this->forbidden('You cannot delete this exam question.');
        }

        $examId = (int) $q['exam_id'];
        Database::transaction(function () use ($id, $examId) {
            Database::delete('exam_questions', 'id = :id', ['id' => $id]);
            $this->recomputeExamAvg($examId);
        });

        return $this->ok(null, 'Deleted.');
    }
}
