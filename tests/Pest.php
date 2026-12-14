<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

uses(TestCase::class)->in('Feature');
uses(TestCase::class)->in('Unit/Database');
uses(RefreshDatabase::class)->in('Feature/Identity');
uses(RefreshDatabase::class)->in('Feature/Pets');
uses(RefreshDatabase::class)->in('Feature/Tasks');
uses(RefreshDatabase::class)->in('Feature/Progress');
uses(RefreshDatabase::class)->in('Feature/Focus');
