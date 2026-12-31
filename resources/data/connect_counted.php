<?php

/** ما يعدّه مزوّدٌ وأين يقف، وما يسمّي المبلغ، وكلُّ ما يميّز صفّاً عن آخر. لـ`Connect\Adapters\Known` */
return [
    'google_play' => [
        [
            'installs' => [['Daily Device Installs'], 'devices'], 'removals' => [['Daily Device Uninstalls'], 'devices'], 'updates' => [['Daily Device Upgrades'], 'devices'],
            'crashes' => [['Daily Crashes'], 'crashes'], 'not_answering' => [['Daily ANRs'], 'crashes'],
        ],
        [], ['Package Name', 'Country', 'App Version Code'],
    ],
    'openai' => [
        [
            'tokens_in' => [['input_uncached_tokens'], 'tokens'], 'cache_read_tokens' => [['input_cached_tokens'], 'tokens'], 'cache_write_tokens' => [['input_cache_write_tokens'], 'tokens'], 'tokens_out' => [['output_tokens'], 'tokens'],
            'images' => [['images'], 'images'], 'spoken_characters' => [['characters'], 'characters'], 'heard_seconds' => [['seconds'], 'seconds'], 'calls' => [['num_model_requests'], 'requests'],
        ],
        ['line_item'], ['object', 'line_item', 'project_id', 'model'],
    ],
    'openai_embeddings' => [['embedded_tokens' => [['input_tokens'], 'tokens'], 'calls' => [['num_model_requests'], 'requests']], [], ['object', 'project_id', 'model']],
    'anthropic' => [
        [
            'tokens_in' => [['usage.uncached_input_tokens'], 'tokens'], 'cache_read_tokens' => [['usage.cache_read_input_tokens'], 'tokens'],
            'cache_write_tokens' => [['usage.cache_creation.ephemeral_1h_input_tokens', 'usage.cache_creation.ephemeral_5m_input_tokens'], 'tokens'],
            'tokens_out' => [['usage.output_tokens'], 'tokens'], 'web_searches' => [['usage.server_tool_use.web_search_requests'], 'requests'], 'calls' => [['usage.requests'], 'requests'],
        ],
        ['group.model', 'group.cost_type', 'group.token_type'], ['group.product', 'group.model', 'group.cost_type', 'group.token_type'],
    ],
];
