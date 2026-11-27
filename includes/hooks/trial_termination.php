<?php

/**
 * Trial termination hook for WHMCS.
 *
 * Runs once a day with the WHMCS cron. Terminates trial services whose
 * Next Due Date passed more than a set number of days ago.
 *
 * Edit the settings in trial_termination_config() below, then copy this
 * file to <whmcs>/includes/hooks/trial_termination.php.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

if (!function_exists('trial_termination_config')) {
    /**
     * Settings for the trial termination hook.
     *
     * @return array
     */
    function trial_termination_config()
    {
        return array(
            // Product IDs of your trial products. Find the ID in
            // System Settings, Products/Services, then edit the product.
            'productIds' => array(),

            // Terminate this many days after the Next Due Date.
            'daysAfterExpiry' => 7,

            // Only services in these statuses get terminated.
            'statuses' => array('Active', 'Suspended'),

            // Stop after this many terminations in one cron run.
            'maxPerRun' => 50,

            // true: log what would happen and change nothing.
            // Set to false once the Activity Log shows the right services.
            'dryRun' => true,
        );
    }
}

if (!class_exists('TrialTerminator')) {
    /**
     * Finds expired trial services and terminates them.
     *
     * Database and API access come in as callables, so tests run
     * without WHMCS.
     */
    class TrialTerminator
    {
        /** @var array */
        private $config;

        /** @var callable fn(int[] $productIds, string[] $statuses, string $cutoff): array */
        private $finder;

        /** @var callable fn(array $service): array{result: string, message?: string} */
        private $terminator;

        /** @var callable fn(string $message): void */
        private $logger;

        /**
         * @param array         $config     Settings from trial_termination_config().
         * @param callable|null $finder     Returns expired services as arrays.
         * @param callable|null $terminator Terminates one service.
         * @param callable|null $logger     Writes one Activity Log line.
         */
        public function __construct(
            array $config,
            $finder = null,
            $terminator = null,
            $logger = null
        ) {
            $this->config = array_merge(array(
                'productIds' => array(),
                'daysAfterExpiry' => 7,
                'statuses' => array('Active', 'Suspended'),
                'maxPerRun' => 50,
                'dryRun' => true,
            ), $config);
            $this->finder = $finder ?: array(__CLASS__, 'findExpiredServices');
            $this->terminator = $terminator ?: array(__CLASS__, 'terminateService');
            $this->logger = $logger ?: 'logActivity';
        }

        /**
         * Terminate every expired trial service.
         *
         * @param string|null $today Date as Y-m-d. Defaults to the current date.
         *
         * @return array Counts: found, terminated, failed, skipped.
         */
        public function run($today = null)
        {
            $summary = array('found' => 0, 'terminated' => 0, 'failed' => 0, 'skipped' => 0);

            $productIds = array_values(array_filter(
                array_map('intval', (array) $this->config['productIds']),
                function ($id) {
                    return $id > 0;
                }
            ));
            if (!$productIds) {
                $this->log('No trial product IDs set. Nothing to do.');
                return $summary;
            }

            $days = (int) $this->config['daysAfterExpiry'];
            if ($days < 0) {
                $this->log('daysAfterExpiry is negative. Nothing to do.');
                return $summary;
            }

            $cutoff = self::cutoffDate($today === null ? date('Y-m-d') : $today, $days);
            $services = call_user_func(
                $this->finder,
                $productIds,
                array_values((array) $this->config['statuses']),
                $cutoff
            );
            $summary['found'] = count($services);

            $max = max(0, (int) $this->config['maxPerRun']);
            $dryRun = (bool) $this->config['dryRun'];

            foreach ($services as $index => $service) {
                $label = self::label($service);

                if ($max > 0 && $index >= $max) {
                    $summary['skipped']++;
                    continue;
                }

                if ($dryRun) {
                    $this->log('Dry run. Would terminate ' . $label . '.');
                    $summary['skipped']++;
                    continue;
                }

                $result = call_user_func($this->terminator, $service);
                if (isset($result['result']) && $result['result'] === 'success') {
                    $this->log('Terminated ' . $label . '.');
                    $summary['terminated']++;
                } else {
                    $error = isset($result['message']) ? $result['message'] : 'Unknown error';
                    $this->log('Failed to terminate ' . $label . ': ' . $error);
                    $summary['failed']++;
                }
            }

            if ($max > 0 && $summary['found'] > $max) {
                $this->log(sprintf(
                    'Reached maxPerRun of %d. %d services wait for the next run.',
                    $max,
                    $summary['found'] - $max
                ));
            }

            $this->log(sprintf(
                'Run finished. Cutoff %s. Found %d, terminated %d, failed %d, skipped %d.',
                $cutoff,
                $summary['found'],
                $summary['terminated'],
                $summary['failed'],
                $summary['skipped']
            ));

            return $summary;
        }

        /**
         * Services with a Next Due Date before this date count as expired.
         *
         * @param string $today Y-m-d
         * @param int    $days
         *
         * @return string Y-m-d
         */
        public static function cutoffDate($today, $days)
        {
            $date = new \DateTimeImmutable($today);
            return $date->modify('-' . (int) $days . ' days')->format('Y-m-d');
        }

        /**
         * Default finder. Reads tblhosting through the WHMCS database layer.
         *
         * @param int[]    $productIds
         * @param string[] $statuses
         * @param string   $cutoff Y-m-d
         *
         * @return array[]
         */
        public static function findExpiredServices(array $productIds, array $statuses, $cutoff)
        {
            $rows = \WHMCS\Database\Capsule::table('tblhosting')
                ->join('tblproducts', 'tblproducts.id', '=', 'tblhosting.packageid')
                ->whereIn('tblhosting.packageid', $productIds)
                ->whereIn('tblhosting.domainstatus', $statuses)
                ->where('tblhosting.nextduedate', '>', '0000-00-00')
                ->where('tblhosting.nextduedate', '<', $cutoff)
                ->orderBy('tblhosting.nextduedate')
                ->orderBy('tblhosting.id')
                ->get(array(
                    'tblhosting.id',
                    'tblhosting.userid',
                    'tblhosting.domain',
                    'tblhosting.nextduedate',
                    'tblproducts.servertype',
                ));

            $services = array();
            foreach ($rows as $row) {
                $services[] = (array) $row;
            }
            return $services;
        }

        /**
         * Default terminator. Uses the module for services that have one.
         * Services without a module get the status Terminated.
         *
         * @param array $service
         *
         * @return array
         */
        public static function terminateService(array $service)
        {
            if (!empty($service['servertype'])) {
                return localAPI('ModuleTerminate', array('serviceid' => (int) $service['id']));
            }

            return localAPI('UpdateClientProduct', array(
                'serviceid' => (int) $service['id'],
                'status' => 'Terminated',
                'terminationdate' => date('Y-m-d'),
            ));
        }

        /**
         * @param array $service
         *
         * @return string
         */
        private static function label(array $service)
        {
            $label = 'trial service #' . (int) $service['id'];
            if (isset($service['userid'])) {
                $label .= ' (client #' . (int) $service['userid'] . ')';
            }
            if (!empty($service['nextduedate'])) {
                $label .= ', expired ' . $service['nextduedate'];
            }
            return $label;
        }

        /**
         * @param string $message
         *
         * @return void
         */
        private function log($message)
        {
            call_user_func($this->logger, 'Trial Termination: ' . $message);
        }
    }
}

if (function_exists('add_hook')) {
    add_hook('DailyCronJob', 1, function ($vars) {
        try {
            $terminator = new TrialTerminator(trial_termination_config());
            $terminator->run();
        } catch (\Throwable $e) {
            logActivity('Trial Termination: Run stopped with an error: ' . $e->getMessage());
        }
    });
}
