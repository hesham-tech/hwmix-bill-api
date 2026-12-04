<?php

namespace Modules\ExportImport\Jobs;

/** Compatibility for existing queued payloads; new deliveries use a distinct class name. */
class QueuedExportJob extends PrivateExportJob {}
