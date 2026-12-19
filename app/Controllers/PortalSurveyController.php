<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\Guidance\SurveyService;
use RuntimeException;
use Throwable;

final class PortalSurveyController extends BaseController
{
    public function index()
    {
        try {
            $query = $this->request->getGet();
            $filters = \App\Services\PortalContent::filters($query, ['all', 'available', 'submitted', 'closed']);
            $surveyService = new SurveyService();
            $generalSummary = $surveyService->available($query, 0, 0);
            $combinedCounts = $generalSummary['counts'] ?? array_fill_keys(['all', 'available', 'submitted', 'closed'], 0);
            $hasProfile = (bool) ($generalSummary['hasProfile'] ?? false);

            $status = $filters['status'];
            $combinedFiltered = (int) ($combinedCounts[$status] ?? 0);

            $perPage = $filters['per_page'];
            $totalPages = max(1, (int) ceil($combinedFiltered / $perPage));
            $page = max(1, min($totalPages, $filters['page']));
            $offset = ($page - 1) * $perPage;

            $items = [];
            if ($hasProfile && $perPage > 0) {
                $items = $surveyService->available($query, $offset, $perPage)['items'] ?? [];
            }

            $miAssignments = [];
            $miUnavailable = false;

            $filters['page'] = $page;
            $pagination = [
                'page'     => $page,
                'per_page' => $perPage,
                'total'    => $combinedCounts['all'],
                'filtered' => $combinedFiltered,
                'pages'    => $totalPages,
            ];

            $this->response->setHeader('Cache-Control', 'private, no-store');
            $viewData = [
                'title'         => 'Surveys',
                'baseUrl'       => site_url('portal/surveys'),
                'items'         => $items,
                'miAssignments' => $miAssignments,
                'counts'        => $combinedCounts,
                'pagination'    => $pagination,
                'filters'       => $filters,
                'hasProfile'    => $hasProfile,
                'nowUtc'        => $generalSummary['nowUtc'] ?? gmdate('Y-m-d H:i:s'),
            ];
            if ($miUnavailable) {
                $viewData['miAssignmentsUnavailable'] = true;
            }
            return view('surveys/portal_index', $viewData);
        } catch (\InvalidArgumentException $error) {
            return $this->failure(new RuntimeException($error->getMessage(), 422));
        } catch (Throwable $e) { return $this->failure($e); }
    }

    public function show(int $id)
    {
        try {
            $survey = (new SurveyService())->form($id);
            $this->response->setHeader('Cache-Control', 'private, no-store');
            return view('surveys/take', ['title' => $survey['title'], 'survey' => $survey]);
        } catch (Throwable $e) { return $this->failure($e); }
    }

    public function attachment(int $id)
    {
        try {
            $file = (new SurveyService())->portalAttachment($id);
            $disposition = $this->request->getGet('download') === '1' ? 'attachment' : 'inline';

            return $this->response
                ->setHeader('Content-Type', $file['mime'])
                ->setHeader('Content-Disposition', $disposition . '; filename="' . $file['name'] . '"')
                ->setHeader('X-Content-Type-Options', 'nosniff')
                ->setHeader('Cache-Control', 'private, no-store')
                ->setHeader('X-Frame-Options', 'SAMEORIGIN')
                ->setHeader('Content-Security-Policy', "default-src 'none'; frame-ancestors 'self'")
                ->setBody((string) file_get_contents($file['full_path']));
        } catch (Throwable $e) {
            return $this->failure($e);
        }
    }

    public function submit(int $id)
    {
        try {
            $post = $this->request->getPost();
            unset($post[csrf_token()]);
            if (array_diff(array_keys($post), ['answers', 'answers_other']) !== []) { throw new RuntimeException('Unexpected submission fields.', 422); }
            $evidenceFile = $this->request->getFile('evidence_attachment');
            (new SurveyService())->submit($id, $post['answers'] ?? [], $post['answers_other'] ?? [], $evidenceFile);
            // No withInput(): answers must never enter session old-input or flash storage.
            $message = 'Your identified survey response has been submitted.';
            session()->setFlashdata('success', $message);
            if ($this->request->isAJAX()) {
                return $this->response->setHeader('Cache-Control', 'private, no-store')->setJSON([
                    'success' => true, 'message' => $message, 'redirect' => site_url('portal/surveys'),
                    'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()],
                ]);
            }
            return redirect()->to(site_url('portal/surveys'))->setHeader('Cache-Control', 'private, no-store');
        } catch (Throwable $e) { return $this->failure($e); }
    }

    private function failure(Throwable $e)
    {
        $status = $e instanceof RuntimeException && in_array($e->getCode(), [401, 403, 404, 409, 422, 503], true) ? $e->getCode() : 503;
        $detail = $status === 503 ? 'Surveys are temporarily unavailable. Contact the administrator.' : $e->getMessage();

        return \App\Services\Http\ProblemDetailsResponder::respond(
            $this->response,
            $status,
            \App\Services\Http\ProblemDetailsResponder::codeFor($status),
            \App\Services\Http\ProblemDetailsResponder::titleFor($status),
            $detail,
            null,
            ['csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()]]
        );
    }
}
