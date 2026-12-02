<?php

namespace App\Domain\Documents\Policies;

use App\Domain\Documents\Models\Document;
use App\Domain\Students\Models\Student;
use App\Models\User;

class DocumentPolicy
{
    public function create(User $user): bool
    {
        return $user->hasRole('admin');
    }

    public function view(User $user, Document $document): bool
    {
        if ($document->structure_id !== $user->structure_id) {
            return false;
        }

        if ($user->hasRole('admin')) {
            return true;
        }

        if (! $user->hasRole('moniteur')) {
            return false;
        }

        $subject = $document->documentable;

        return $subject instanceof Student
            ? $user->can('view', $subject)
            : $subject !== null;
    }

    public function delete(User $user, Document $document): bool
    {
        return $user->hasRole('admin') && $document->structure_id === $user->structure_id;
    }

    public function review(User $user, Document $document): bool
    {
        return $user->hasRole('admin') && $document->structure_id === $user->structure_id;
    }
}
