<?php
include_once dirname(__FILE__) . '/../../siteRoutes/SiteRouteUtils.php';
include_once dirname(__FILE__) . '/../../HAXCMSJobs.php';
// job kinds must be registered wherever a queued job can be run
include_once dirname(__FILE__) . '/../../HAXCMSJobKinds.php';
/**
 * Long-running jobs (haxtheweb/issues#3460):
 * GET  v1/jobs                 the signed-in person's jobs, newest first
 * GET  v1/jobs/:jobId          one job (a stalled or late job is failed here)
 * POST v1/jobs/:jobId/cancel   cancel a queued or working job
 *
 * Starting a job is not a route of its own: the route that does the work
 * calls HAXCMSJobs::startJob(). Contract:
 * https://github.com/haxtheweb/json-outline-schema/blob/master/ENTITIES.md#jobs-the-job-entity
 *
 * Invariant: a person only ever sees their own jobs; another person's job
 * is answered exactly like a job that does not exist (404), so the answer
 * never says whether it exists.
 * Mirrors haxcms-nodejs src/systemRoutes/v1/routes/jobs.js.
 */
return function ($context) {
    $apiBasePath = isset($context->apiBasePath) ? $context->apiBasePath : '/system/api';
    $route = isset($context->routeSuffix) && is_string($context->routeSuffix) ? $context->routeSuffix : '';
    $send = function ($statusCode, $data) use ($route, $apiBasePath) {
        SiteRouteUtils::sendFormattedResponse(
            $data,
            array('statusCode' => $statusCode, 'allowedFormats' => array('json'), 'defaultFormat' => 'json'),
            $route,
            $apiBasePath
        );
    };
    $haxcms = $GLOBALS['HAXCMS'];
    $owner = method_exists($haxcms, 'getActiveUserName') ? $haxcms->getActiveUserName() : '';
    $owner = is_string($owner) ? $owner : '';
    $jobs = HAXCMSJobs::forHAXCMS($haxcms);
    $jobId = (string) $context->getParam('jobId', '');
    try {
        if ($jobId === '') {
            $listed = $jobs->listJobs($owner);
            HAXCMSJobs::runLater($jobs, $listed['next']);
            $send(200, array('jobs' => $listed['jobs']));
            return;
        }
        if (strtoupper((string) $context->method) === 'POST') {
            $cancelled = $jobs->cancel($jobId, $owner);
            $send(200, array('job' => $cancelled['job']));
            return;
        }
        $read = $jobs->get($jobId, $owner);
        HAXCMSJobs::runLater($jobs, $read['next']);
        $send(200, array('job' => $read['job']));
    } catch (HAXCMSJobsException $e) {
        $message = $e->errorCode === 'not-found'
            ? 'Job not found'
            : ($e->errorCode === 'job-finished' ? 'This job has already finished' : $e->getMessage());
        $send($e->status, array('message' => $message));
    }
};
