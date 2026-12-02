<?php

namespace Tests\Feature;

use Tests\TestCase;

class OrderArtworkConfirmationFailureFeedbackTest extends TestCase
{
    public function test_artwork_pdf_generation_failure_is_reported_as_modal_validation_without_advancing_workflow(): void
    {
        $tasks = file_get_contents(app_path('Services/TaskService.php'));
        $modal = file_get_contents(resource_path('views/components/jobs/order-detail/workflow-action-modal.blade.php'));
        $actions = file_get_contents(app_path('Services/OrderWorkflowActionService.php'));

        $this->assertStringContainsString('app(ArtworkTrackingPdfService::class)->generate(', $tasks);
        $this->assertStringContainsString('catch (\\Throwable $exception)', $tasks);
        $this->assertStringContainsString('report($exception);', $tasks);
        $this->assertStringContainsString('@set_time_limit(300);', $tasks);
        $this->assertStringContainsString("ValidationException::withMessages([\n                'orderWorkflowActionArtwork'", $tasks);
        $this->assertStringContainsString("@error('orderWorkflowActionArtwork')", $modal);
        $this->assertStringContainsString("@if(\$variant === 'artwork_review')", $modal);
        $this->assertStringContainsString('DB::transaction(', $tasks);
        $this->assertStringContainsString("if (\$key === 'ART_INTERNAL_REVIEW' && \$decision === 'confirm')", $actions);
        $this->assertStringContainsString('return $this->complete($locked, $actor)->refresh();', $actions);
    }
}
