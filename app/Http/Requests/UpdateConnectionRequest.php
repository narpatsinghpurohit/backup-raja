<?php

namespace App\Http\Requests;

use App\Services\Neo4j\Neo4jCredentials;
use Illuminate\Foundation\Http\FormRequest;

class UpdateConnectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $rules = [
            'name' => ['sometimes', 'string', 'max:255'],
            'type' => ['sometimes', 'in:s3,mongodb,neo4j,google_drive,s3_destination,local_storage'],
            'credentials' => ['sometimes', 'array'],
        ];

        // Add type-specific validation rules if credentials are being updated
        if ($this->has('credentials')) {
            // Get type from request or from the existing connection
            $type = $this->input('type');
            if (!$type && $this->route('connection')) {
                $type = $this->route('connection')->type;
            }
            
            if (in_array($type, ['s3', 's3_destination'])) {
                $rules['credentials.access_key'] = ['required', 'string'];
                $rules['credentials.secret_key'] = ['required', 'string'];
                $rules['credentials.region'] = ['required', 'string'];
                $rules['credentials.bucket'] = ['required', 'string'];
            } elseif ($type === 'mongodb') {
                $rules['credentials.uri'] = ['required', 'string'];
                $rules['credentials.database'] = ['required', 'string'];
            } elseif ($type === 'neo4j') {
                $rules = array_merge($rules, Neo4jCredentials::rules(false));
            } elseif ($type === 'google_drive') {
                // For Google Drive, access_token is only required if it's provided (non-empty)
                // This allows folder-only updates without requiring new tokens
                $accessToken = $this->input('credentials.access_token');
                if (!empty($accessToken)) {
                    $rules['credentials.access_token'] = ['required', 'string'];
                } else {
                    $rules['credentials.access_token'] = ['nullable', 'string'];
                }
                $rules['credentials.refresh_token'] = ['nullable', 'string'];
                $rules['credentials.folder_id'] = ['nullable', 'string'];
            } elseif ($type === 'local_storage') {
                $rules['credentials.disk'] = ['required', 'string', 'in:local,public'];
                $rules['credentials.path'] = ['required', 'string'];
            }
        }

        return $rules;
    }

    public function messages(): array
    {
        return [
            'credentials.access_key.required' => 'The access key is required.',
            'credentials.secret_key.required' => 'The secret key is required.',
            'credentials.region.required' => 'The region is required.',
            'credentials.bucket.required' => 'The bucket name is required.',
            'credentials.uri.required' => 'The connection URI is required.',
            'credentials.database.required' => 'The database name is required.',
            'credentials.access_token.required' => 'The access token is required.',
            'credentials.disk.required' => 'The storage disk is required.',
            'credentials.disk.in' => 'The storage disk must be either local or public.',
            'credentials.path.required' => 'The storage path is required.',
            ...Neo4jCredentials::messages(),
        ];
    }
}
