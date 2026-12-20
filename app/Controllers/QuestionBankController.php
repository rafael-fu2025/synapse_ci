<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\Guidance\QuestionBankService;
use RuntimeException;
use Throwable;

final class QuestionBankController extends BaseController
{
    public function index()
    {
        return $this->respond(fn () => view('question_bank/index', (new QuestionBankService())->listing($this->request->getGet())
            + [
                'title'       => 'Guidance Question Bank',
                'baseUrl'     => site_url('guidance/question-bank'),
                'breadcrumbs' => [
                    ['label' => 'Guidance', 'url' => site_url('/guidance')],
                    ['label' => 'Surveys', 'url' => site_url('/guidance/surveys')],
                    ['label' => 'Question Bank', 'url' => ''],
                ],
            ]));
    }

    public function catalog()
    {
        return $this->respond(fn () => $this->response->setJSON(['success' => true] + (new QuestionBankService())->listing($this->request->getGet(), true)));
    }

    public function create()
    {
        return $this->respond(function () { (new QuestionBankService())->actor(); return $this->editor(); });
    }

    public function edit(int $id)
    {
        return $this->respond(function () use ($id) {
            $entry = (new QuestionBankService())->get($id);
            if ($entry['status'] !== 'active') throw new RuntimeException('Archived questions cannot be edited.', 409);
            return $this->editor($entry);
        });
    }

    public function show(int $id)
    {
        return $this->respond(function () use ($id) {
            try {
                $historyPage = \App\Libraries\TablePage::forList($this->request->getGet(), 'history_page');
            } catch (\InvalidArgumentException $exception) {
                // respond() deliberately exposes only coded RuntimeException failures.
                throw new RuntimeException($exception->getMessage(), 422, $exception);
            }
            $service = new QuestionBankService();
            return view('question_bank/show', $service->history($id, $historyPage) + [
                'selected'    => $service->get($id, $this->request->getGet('revision')),
                'title'       => 'Question Revision History',
                'baseUrl'     => site_url('guidance/question-bank'),
                'breadcrumbs' => [
                    ['label' => 'Guidance', 'url' => site_url('/guidance')],
                    ['label' => 'Surveys', 'url' => site_url('/guidance/surveys')],
                    ['label' => 'Question Bank', 'url' => site_url('/guidance/question-bank')],
                    ['label' => 'Question #' . $id, 'url' => ''],
                ],
            ]);
        });
    }

    public function store()
    {
        return $this->respond(function () {
            (new QuestionBankService())->create($this->input());
            return $this->success('Question added to the bank.', $this->listRefresh());
        });
    }

    public function update(int $id)
    {
        return $this->respond(function () use ($id) {
            (new QuestionBankService())->update($id, $this->input());
            return $this->success('New question revision saved. Existing survey copies are unchanged.', $this->listRefresh());
        });
    }

    public function archive(int $id)
    {
        return $this->respond(function () use ($id) {
            (new QuestionBankService())->archive($id, $this->request->getPost('version'));
            return $this->success('Question archived. Existing survey copies and revision history remain available.', $this->listRefresh());
        });
    }

    public function restore(int $id)
    {
        return $this->respond(function () use ($id) {
            (new QuestionBankService())->restore($id, $this->request->getPost('version'));
            return $this->success('Question restored to active library.', $this->listRefresh());
        });
    }

    public function bulkGroup()
    {
        return $this->respond(function () {
            $rawIds = $this->request->getPost('ids');
            $ids = is_array($rawIds) ? $rawIds : [];
            $action = (string) ($this->request->getPost('bulk_action') ?? 'assign');
            $groupName = $action === 'ungroup'
                ? ''
                : trim((string) ($this->request->getPost('category') ?? ''));

            if ($action !== 'ungroup' && $groupName === '') {
                throw new RuntimeException('Enter or pick a target group name, or click Ungroup to remove questions from their group.', 422);
            }

            $updated = (new QuestionBankService())->assignGroupToMany($ids, $groupName);
            $message = $groupName === ''
                ? ($updated > 0 ? "Removed {$updated} question" . ($updated === 1 ? '' : 's') . ' from their group.' : 'Selected questions are already ungrouped.')
                : ($updated > 0 ? "Moved {$updated} question" . ($updated === 1 ? '' : 's') . " to group \"{$groupName}\"." : "Selected questions are already in group \"{$groupName}\".");

            return $this->success($message, $this->listRefresh());
        });
    }

    private function editor(?array $entry = null): string
    {
        $base = site_url('guidance/question-bank');
        $groups = (new QuestionBankService())->groups();
        return view('question_bank/form', [
            'entry'         => $entry,
            'groups'        => $groups,
            'title'         => $entry === null ? 'Add Bank Question' : 'Revise Bank Question',
            'cancelUrl'     => $base,
            'formModalPage' => true,
            'formAction'    => $base . ($entry === null ? '/store' : '/' . $entry['id'] . '/update'),
        ]);
    }

    private function input(): array
    {
        $input = $this->request->getPost();
        unset($input[csrf_token()]);
        return $input;
    }

    private function success(string $message, ?array $refresh = null)
    {
        if ($this->request->getHeaderLine('X-Synapse-Feedback') !== 'toast') {
            session()->setFlashdata('success', $message);
        }
        if ($this->json()) {
            $payload = ['success' => true, 'message' => $message,
                'redirect' => site_url('guidance/question-bank'), 'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()]];
            if ($refresh !== null) { $payload['refresh'] = $refresh; }
            return $this->response->setJSON($payload);
        }
        return redirect()->to(site_url('guidance/question-bank'))->setHeader('Cache-Control', 'private, no-store');
    }

    private function listRefresh(): ?array
    {
        if ($this->request->getHeaderLine('X-Synapse-Feedback') !== 'toast') { return null; }

        return $this->refreshRegionsOrNavigate('question-bank.list', ['results'], site_url('guidance/question-bank'));
    }

    private function json(): bool
    {
        return $this->request->isAJAX() || str_contains(strtolower($this->request->getHeaderLine('Accept')), 'json');
    }

    private function respond(callable $operation)
    {
        $this->response->setHeader('Cache-Control', 'private, no-store');
        try { return $operation(); }
        catch (Throwable $e) {
            $status = $e instanceof RuntimeException && in_array($e->getCode(), [401, 403, 404, 409, 422], true) ? $e->getCode() : 503;
            if ($status === 503) log_message('error', 'Question bank operation failed: {exception}', ['exception' => $e]);
            $message = $status === 503 ? 'The question bank is temporarily unavailable. Contact the administrator.' : $e->getMessage();
            $this->response->setStatusCode($status);
            if ($this->json()) return $this->response->setJSON(['success' => false, 'message' => $message,
                'csrf' => ['name' => csrf_token(), 'hash' => csrf_hash()]]);
            if (\App\Services\ErrorPageRenderer::wantsHtml($this->request)) {
                return \App\Services\ErrorPageRenderer::htmlResponse($this->response, $status, $message);
            }
            return $this->response->setContentType('text/plain')->setBody($message);
        }
    }
}
