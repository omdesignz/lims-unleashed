<?php

namespace App\Support;

use Maatwebsite\Excel\Concerns\Import;
use Maatwebsite\Excel\Concerns\WithHeadingRow;

class ProposalTemplatesSpreadsheetImport implements Import, WithHeadingRow {}
