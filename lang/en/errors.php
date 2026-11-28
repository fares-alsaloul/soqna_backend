<?php

// General error messages (docs/api/error-codes.md §1). Keys match ErrorCode::translationKey().
return [
    'validation_failed' => 'The submitted data is invalid.',
    'unauthenticated' => 'Please sign in to continue.',
    'forbidden' => 'You do not have permission to perform this action.',
    'not_found' => 'The requested resource was not found.',
    'too_many_requests' => 'Too many requests. Please try again later.',
    'duplicate_request' => 'This request was already submitted with different data.',
    'conflict_state' => 'This action is not allowed in the current state.',
    'server_error' => 'An unexpected error occurred. Please try again later.',
    'request_failed' => 'The request could not be processed.',
];
