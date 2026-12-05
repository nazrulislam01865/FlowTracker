<?php

namespace Tests\Unit;

use App\Models\Document;
use App\Models\FlowJob;
use App\Models\Task;
use App\Services\Orders\SampleWorkflowService;
use PHPUnit\Framework\TestCase;

final class SampleWorkflowStateTest extends TestCase
{
    public function test_one_conditional_task_exposes_each_sample_handoff_without_new_task_rows(): void
    {
        $statuses = [
            'Ready' => ['request', 'Request sample'],
            'Sample: Supplier Preparing' => ['supplier_prepare', 'View request'],
            'Sample: Awaiting Receipt' => ['flow_receive', 'Confirm sample received'],
            'Sample: Awaiting Decision' => ['flow_decision', 'Record sample decision'],
            'Sample: Supplier Revision' => ['supplier_revision', 'View revision'],
            'Sample: Awaiting Shipment' => ['flow_ship', 'Record sample shipment'],
            'Completed' => ['approved', 'View sample details'],
        ];

        foreach ($statuses as $status => [$state, $action]) {
            $task = new Task();
            $task->status = $status;
            self::assertSame($state, SampleWorkflowService::state($task));
            self::assertSame($action, SampleWorkflowService::presentation($task)['action']);
        }
    }

    public function test_supplier_only_prepares_sample_or_sends_images_and_does_not_handle_shipping(): void
    {
        $task = new Task();
        $task->status = 'Sample: Supplier Preparing';
        self::assertSame('Prepare physical sample', SampleWorkflowService::supplierPresentation($task, ['kind' => 'physical'])['title']);
        self::assertSame('Submit sample files', SampleWorkflowService::supplierPresentation($task, ['kind' => 'images'])['title']);

        $task->status = 'Sample: Awaiting Shipment';
        self::assertSame('Sample approved', SampleWorkflowService::supplierPresentation($task, ['kind' => 'physical'])['title']);
        self::assertSame('Onward shipment managed in FlowTracker Main ERP', SampleWorkflowService::supplierPresentation($task, ['kind' => 'physical'])['description']);
    }

    public function test_retry_is_only_available_for_the_current_failed_file_after_supplier_submission(): void
    {
        $sample = ['kind' => 'images', 'state' => 'flow_decision', 'email_status' => 'failed',
            'image_document_id' => 51, 'email_to' => 'buyer@example.com'];
        self::assertTrue(SampleWorkflowService::canRetryEmail($sample));
        self::assertTrue(SampleWorkflowService::canRetryEmail(array_replace($sample, ['state' => 'approved'])));
        foreach ([['email_status' => 'sent'], ['email_status' => 'skipped'], ['kind' => 'physical'],
            ['state' => 'supplier_revision'], ['state' => 'supplier_prepare'], ['image_document_id' => null],
            ['email_to' => '']] as $override) {
            self::assertFalse(SampleWorkflowService::canRetryEmail(array_replace($sample, $override)));
        }
    }

    public function test_sample_review_uses_the_exact_submitted_document_or_legacy_supplier_attachment(): void
    {
        $job = (new FlowJob())->forceFill(['id' => 340]);
        $task = (new Task())->forceFill(['id' => 13193, 'flow_job_id' => 340]);
        $image = static fn (int $id, array $overrides = []) => (new Document())->forceFill(array_merge([
            'id' => $id, 'flow_job_id' => 340, 'task_id' => 13193, 'name' => 'sample.jpg',
            'mime_type' => 'image/jpeg', 'note' => 'Uploaded from Supplier Portal by Supplier',
        ], $overrides));
        $original = $image(10);
        $revision = $image(20);
        $job->setRelation('documents', collect([
            $revision, $original, $image(30, ['note' => 'Internal upload']),
            $image(40, ['task_id' => 99]), $image(50, ['flow_job_id' => 99]),
            $image(60, ['mime_type' => 'application/pdf']), $image(70, ['name' => 'other.jpg']),
        ]));
        $sample = ['kind' => 'images', 'state' => 'flow_decision', 'image_name' => 'sample.jpg'];

        self::assertSame($original, SampleWorkflowService::reviewImage($job, $task, $sample + ['image_document_id' => 10]));
        self::assertSame($revision, SampleWorkflowService::reviewImage($job, $task, $sample));
        self::assertSame($revision, SampleWorkflowService::reviewImage($job, $task, $sample + ['image_document_id' => 20]));
        self::assertNull(SampleWorkflowService::reviewImage($job, $task, $sample + ['image_document_id' => 999]));
        self::assertNull(SampleWorkflowService::reviewImage($job, $task, $sample + ['image_document_id' => 40]));
        self::assertNull(SampleWorkflowService::reviewImage($job, $task, $sample + ['image_document_id' => 50]));
        self::assertNull(SampleWorkflowService::reviewImage($job, $task, array_replace($sample, ['kind' => 'physical'])));
        self::assertNull(SampleWorkflowService::reviewImage($job, $task, array_replace($sample, ['state' => 'supplier_revision'])));
        self::assertNull(SampleWorkflowService::reviewImage($job, $task, array_replace($sample, ['image_name' => ''])));
        $job->unsetRelation('documents');
        self::assertNull(SampleWorkflowService::reviewImage($job, $task, $sample));
    }

    public function test_sample_review_resolves_documents_and_non_browser_images(): void
    {
        $job = (new FlowJob())->forceFill(['id' => 340]);
        $task = (new Task())->forceFill(['id' => 13193, 'flow_job_id' => 340]);
        foreach (['pdf' => 'application/pdf', 'doc' => 'application/msword',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'heic' => 'image/heic', 'tiff' => 'image/tiff', 'avif' => 'image/avif'] as $extension => $mime) {
            $document = (new Document())->forceFill(['id' => 10, 'flow_job_id' => 340,
                'task_id' => 13193, 'name' => 'sample.'.$extension, 'mime_type' => $mime]);
            $job->setRelation('documents', collect([$document]));
            self::assertSame($document, SampleWorkflowService::reviewImage($job, $task, [
                'kind' => 'images', 'state' => 'flow_decision', 'image_name' => $document->name, 'image_document_id' => 10,
            ]));
        }
    }

    public function test_sample_attachment_policy_rejects_unsafe_or_mislabeled_files(): void
    {
        $policy = \App\Support\SampleAttachment::class;
        self::assertFalse($policy::matches('svg', 'image/svg+xml'));
        self::assertFalse($policy::matches('jpg', 'text/plain'));
        self::assertFalse($policy::matches('pdf', 'image/jpeg'));
        self::assertFalse($policy::matches('docx', 'application/zip'));
        self::assertFalse($policy::inlineImage('application/pdf'));
        self::assertFalse($policy::inlineImage('image/heic'));
        self::assertTrue($policy::inlineImage('image/avif'));
    }

}
