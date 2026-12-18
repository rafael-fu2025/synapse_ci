<?php

declare(strict_types=1);

namespace App\Controllers\Api\V1;

use App\Services\Guidance\SurveyService;
use CodeIgniter\HTTP\ResponseInterface;

/** Targeted guidance surveys: availability, question form, identified single submission. */
final class SurveysApiController extends ApiV1Controller
{
    public function index(): ResponseInterface
    {
        return $this->run(function (): ResponseInterface {
            $query = [];
            $status = $this->request->getGet('status');
            if (is_string($status) && in_array(strtolower(trim($status)), ['all', 'available', 'submitted', 'closed'], true)) {
                $query['status'] = strtolower(trim($status));
            }
            $search = $this->request->getGet('q');
            if (is_string($search) && mb_strlen(trim($search)) > 0 && mb_strlen($search) <= 100) {
                $query['q'] = trim($search);
            }
            $result = (new SurveyService())->available($query);
            return $this->ok([
                'data' => $result['items'],
                'meta' => $result['pagination'],
                'filters' => $result['filters'],
                'counts' => $result['counts'],
                'has_profile' => $result['hasProfile'],
            ]);
        });
    }

    public function show(int $id): ResponseInterface
    {
        return $this->run(function () use ($id): ResponseInterface {
            return $this->ok(['data' => (new SurveyService())->form($id)]);
        });
    }

    public function attachment(int $id): ResponseInterface
    {
        return $this->run(function () use ($id): ResponseInterface {
            $file = (new SurveyService())->portalAttachment($id);
            $disposition = $this->request->getGet('download') === '1' ? 'attachment' : 'inline';

            return $this->response
                ->setContentType($file['mime'])
                ->setHeader('Content-Disposition', $disposition . '; filename="' . $file['name'] . '"')
                ->setHeader('X-Content-Type-Options', 'nosniff')
                ->setHeader('Cache-Control', 'private, no-store')
                ->setHeader('Content-Security-Policy', "default-src 'none'")
                ->setBody((string) file_get_contents($file['full_path']));
        });
    }

    public function submit(int $id): ResponseInterface
    {
        return $this->run(function () use ($id): ResponseInterface {
            $contentType = strtolower($this->request->getHeaderLine('Content-Type'));
            $evidenceFile = null;
            if (str_contains($contentType, 'multipart/form-data')) {
                $rawAnswers = $this->request->getPost('answers');
                if ($rawAnswers === null || $rawAnswers === '') {
                    $answers = [];
                } elseif (is_string($rawAnswers)) {
                    $decoded = json_decode($rawAnswers, true);
                    $answers = is_array($decoded) ? $decoded : null;
                } elseif (is_array($rawAnswers)) {
                    $answers = $rawAnswers;
                } else {
                    $answers = null;
                }
                $evidenceFile = $this->request->getFile('evidence_attachment');
            } else {
                $payload = $this->jsonBody();
                $answers = $payload['answers'] ?? null;
            }
            if (!is_array($answers)) {
                return $this->fail(422, 'validation_failed', 'Survey answers are required.',
                    ['answers' => ['Submit your answers before sending.']]);
            }
            $responseId = (new SurveyService())->submit($id, $answers, [], $evidenceFile);
            return $this->ok(['data' => ['response_id' => $responseId]], 201);
        });
    }
}
