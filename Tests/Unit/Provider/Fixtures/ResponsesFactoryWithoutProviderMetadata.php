<?php

declare(strict_types=1);

/*
 * This file is part of TYPO3 CMS-based extension "aim" by b13.
 *
 * It is free software; you can redistribute it and/or modify it under
 * the terms of the GNU General Public License, either version 2
 * of the License, or any later version.
 */

namespace B13\Aim\Tests\Unit\Provider\Fixtures;

use Symfony\AI\Platform\Bridge\OpenResponses\Factory;

/**
 * The Open Responses factory under a name AiM does not recognise as a bridge
 * that takes provider metadata, so the request body can be checked for a
 * bridge without support.
 */
final class ResponsesFactoryWithoutProviderMetadata extends Factory {}
