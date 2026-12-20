<?php

// Endereços mantidos pelo sistema. Credenciais e seleção de ambiente pertencem à empresa.
return [
    'nfse' => [
        'homologacao' => [
            'adn_recepcao_url' => 'https://adn.producaorestrita.nfse.gov.br',
            'adn_distribuicao_url' => 'https://adn.producaorestrita.nfse.gov.br/contribuintes',
            'sefin_url' => 'https://sefin.producaorestrita.nfse.gov.br/API/SefinNacional',
        ],
        'producao' => [
            'adn_recepcao_url' => 'https://adn.nfse.gov.br/v2',
            'adn_recepcao_legacy_url' => 'https://adn.nfse.gov.br',
            'adn_distribuicao_url' => 'https://adn.nfse.gov.br/contribuintes',
            'sefin_url' => 'https://sefin.nfse.gov.br/v2',
            'sefin_legacy_url' => 'https://sefin.nfse.gov.br/SefinNacional',
        ],
    ],
];
