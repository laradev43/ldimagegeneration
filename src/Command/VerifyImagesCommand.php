<?php
/**
* 2007-2025 PrestaShop
*
* NOTICE OF LICENSE
*
* This source file is subject to the Academic Free License (AFL 3.0)
* that is bundled with this package in the file LICENSE.txt.
* It is also available through the world-wide-web at this URL:
* http://opensource.org/licenses/afl-3.0.php
* If you did not receive a copy of the license and are unable to
* obtain it through the world-wide-web, please send an email
* to license@prestashop.com so we can send you a copy immediately.
*
* DISCLAIMER
*
* Do not edit or add to this file if you wish to upgrade PrestaShop to newer
* versions in the future. If you wish to customize PrestaShop for your
* needs please refer to http://www.prestashop.com for more information.
*
*  @author    PrestaShop SA <contact@prestashop.com>
*  @copyright 2007-2025 PrestaShop SA
*  @license   http://opensource.org/licenses/afl-3.0.php  Academic Free License (AFL 3.0)
*  International Registered Trademark & Property of PrestaShop SA
*/
declare(strict_types=1);

namespace PrestaShop\Module\Ldimagegeneration\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Helper\Table;
use Category;
use Manufacturer;
use Supplier;
use Store;
use ImageType;
use ImageManager;

class VerifyImagesCommand extends Command
{
    private array $lastProcessStats = [];

    private const ENTITY_TYPES = [
        'categories' => [
            'class' => Category::class,
            'dir_constant' => '_PS_CAT_IMG_DIR_',
            'image_types' => 'categories',
            'id_field' => 'id',
        ],
        'manufacturers' => [
            'class' => Manufacturer::class,
            'dir_constant' => '_PS_MANU_IMG_DIR_',
            'image_types' => 'manufacturers',
            'id_field' => 'id',
        ],
        'suppliers' => [
            'class' => Supplier::class,
            'dir_constant' => '_PS_SUPP_IMG_DIR_',
            'image_types' => 'suppliers',
            'id_field' => 'id',
        ],
        'stores' => [
            'class' => Store::class,
            'dir_constant' => '_PS_STORE_IMG_DIR_',
            'image_types' => 'stores',
            'id_field' => 'id',
        ],
    ];

    protected function configure()
    {
        $this
            ->setName('ldimagegeneration:verify-images')
            ->setDescription('Vérifie si les images sont bien générées pour une entité donnée')
            ->addOption(
                'type',
                't',
                InputOption::VALUE_REQUIRED,
                'Type d\'entité (categories, manufacturers, suppliers, stores)'
            )
            ->addOption(
                'entity-id',
                'e',
                InputOption::VALUE_OPTIONAL,
                'ID de l\'entité à vérifier (si non spécifié, vérifie toutes les entités)'
            )
            ->addOption(
                'show-all',
                's',
                InputOption::VALUE_NONE,
                'Afficher les détails de toutes les images (y compris celles qui existent)'
            )
            ->addOption(
                'generate',
                'g',
                InputOption::VALUE_NONE,
                'Générer automatiquement les images manquantes'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $type = $input->getOption('type');
        $entityId = $input->getOption('entity-id');
        $verbose = $input->getOption('show-all');
        $generate = $input->getOption('generate');

        if (!$type) {
            $io->error('Le paramètre --type est requis. Valeurs possibles: categories, manufacturers, suppliers, stores');
            return Command::FAILURE;
        }

        if (!isset(self::ENTITY_TYPES[$type])) {
            $io->error("Type d'entité invalide. Valeurs possibles: " . implode(', ', array_keys(self::ENTITY_TYPES)));
            return Command::FAILURE;
        }

        $config = self::ENTITY_TYPES[$type];
        $class = $config['class'];

        // Si un ID spécifique est fourni
        if ($entityId) {
            // Vérifier que l'entité existe
            $entity = new $class((int) $entityId);
            if (!$entity->id) {
                $io->error("L'entité {$type} avec l'ID {$entityId} n'existe pas.");
                return Command::FAILURE;
            }

            $io->title("Vérification des images pour {$type} ID {$entityId}");
            return $this->processEntity($config, $type, $entityId, $verbose, $generate, $io, $output);
        }

        // Sinon, traiter toutes les entités
        $io->title("Vérification des images pour tous les {$type}");

        $entities = $this->getEntities($config);

        if (empty($entities)) {
            $io->warning("Aucune entité trouvée.");
            return Command::SUCCESS;
        }

        $io->text(sprintf('Nombre d\'entités à traiter: %d', count($entities)));
        $io->newLine();

        $progressBar = $io->createProgressBar(count($entities));
        $progressBar->start();

        $totalEntities = 0;
        $entitiesWithMissing = 0;
        $totalGenerated = 0;
        $totalErrors = 0;

        foreach ($entities as $entity) {
            $result = $this->processEntity($config, $type, $entity->id, false, $generate, $io, $output, true);
            $progressBar->advance();

            // Les résultats sont stockés dans des variables d'instance
            $totalEntities++;
            if (isset($this->lastProcessStats)) {
                if ($this->lastProcessStats['missing'] > 0) {
                    $entitiesWithMissing++;
                }
                $totalGenerated += $this->lastProcessStats['generated'];
                $totalErrors += $this->lastProcessStats['errors'];
            }
        }

        $progressBar->finish();
        $io->newLine(2);

        // Résumé global
        $io->section('Résumé global');
        $io->text(sprintf('Entités traitées: %d', $totalEntities));
        $io->text(sprintf('Entités avec images manquantes: %d', $entitiesWithMissing));

        if ($generate) {
            if ($totalGenerated > 0) {
                $io->success(sprintf('%d image(s) générée(s) au total', $totalGenerated));
            }
            if ($totalErrors > 0) {
                $io->error(sprintf('%d erreur(s) de génération au total', $totalErrors));
            }
        }

        return $entitiesWithMissing > 0 && !$generate ? Command::FAILURE : Command::SUCCESS;
    }

    private function processEntity(array $config, string $type, int $entityId, bool $verbose, bool $generate, SymfonyStyle $io, OutputInterface $output, bool $silent = false): int
    {
        if (!$silent) {
            $io->title("Vérification des images pour {$type} ID {$entityId}");
        }

        // Récupérer les types d'images
        $imageTypes = ImageType::getImagesTypes($config['image_types']);

        if (empty($imageTypes)) {
            $io->warning("Aucun type d'image n'est configuré pour {$type}.");
            return Command::SUCCESS;
        }

        $imgDir = constant($config['dir_constant']);
        $sourceFile = $imgDir . $entityId . '.jpg';

        // Vérifier l'image source
        if (!$silent) {
            $io->section('Image source');
        }
        if (file_exists($sourceFile)) {
            if (!$silent) {
                $fileSize = filesize($sourceFile);
                $dimensions = @getimagesize($sourceFile);
                $io->success("✓ Image source trouvée: {$sourceFile}");
                $io->text(sprintf('  Taille: %s', $this->formatBytes($fileSize)));
                if ($dimensions) {
                    $io->text(sprintf('  Dimensions: %dx%d pixels', $dimensions[0], $dimensions[1]));
                }
            }
        } else {
            if (!$silent) {
                $io->error("✗ Image source introuvable: {$sourceFile}");
            }
            $this->lastProcessStats = ['missing' => 0, 'generated' => 0, 'errors' => 1];
            return Command::FAILURE;
        }

        // Vérifier les miniatures
        if (!$silent) {
            $io->section('Miniatures générées');
        }

        $table = new Table($output);
        $table->setHeaders(['Type d\'image', 'Statut', 'Fichier', 'Dimensions attendues', 'Dimensions réelles', 'Taille']);

        $totalExpected = 0;
        $totalFound = 0;
        $missingImages = [];
        $generatedImages = [];
        $generationErrors = [];

        foreach ($imageTypes as $imageTypeData) {
            $typeName = stripslashes($imageTypeData['name']);
            $destFile = $imgDir . $entityId . '-' . $typeName . '.jpg';
            $totalExpected++;

            $exists = file_exists($destFile);

            // Si l'image n'existe pas et que l'option --generate est activée
            if (!$exists && $generate) {
                if (ImageManager::resize(
                    $sourceFile,
                    $destFile,
                    (int) $imageTypeData['width'],
                    (int) $imageTypeData['height']
                )) {
                    $exists = true;
                    $generatedImages[] = $typeName;
                } else {
                    $generationErrors[] = $typeName;
                }
            }

            if ($exists) {
                $totalFound++;
                $fileSize = filesize($destFile);
                $dimensions = @getimagesize($destFile);
                $status = '✓';
                $actualDimensions = $dimensions ? sprintf('%dx%d', $dimensions[0], $dimensions[1]) : 'N/A';

                // Afficher seulement si --show-all est activé
                if ($verbose) {
                    $statusText = in_array($typeName, $generatedImages) ? '<fg=green>✓ (généré)</>' : '<fg=green>' . $status . '</>';
                    $table->addRow([
                        $typeName,
                        $statusText,
                        basename($destFile),
                        sprintf('%dx%d', $imageTypeData['width'], $imageTypeData['height']),
                        $actualDimensions,
                        $this->formatBytes($fileSize)
                    ]);
                }
            } else {
                $status = '✗';
                $missingImages[] = $typeName;
                // Toujours afficher les images manquantes
                $table->addRow([
                    $typeName,
                    '<fg=red>' . $status . '</>',
                    basename($destFile),
                    sprintf('%dx%d', $imageTypeData['width'], $imageTypeData['height']),
                    'N/A',
                    'N/A'
                ]);
            }

            // Pour les catégories, vérifier aussi les formats thumb
            if ($type === 'categories' && $imageTypeData['name'] === 'category_default') {
                // Format _thumb.jpg
                $thumbFile = $imgDir . $entityId . '_thumb.jpg';
                $totalExpected++;

                $thumbExists = file_exists($thumbFile);

                // Générer si nécessaire
                if (!$thumbExists && $generate) {
                    if (ImageManager::resize(
                        $sourceFile,
                        $thumbFile,
                        (int) $imageTypeData['width'],
                        (int) $imageTypeData['height']
                    )) {
                        $thumbExists = true;
                        $generatedImages[] = 'thumb';
                    } else {
                        $generationErrors[] = 'thumb';
                    }
                }

                if ($thumbExists) {
                    $totalFound++;
                    if ($verbose) {
                        $fileSize = filesize($thumbFile);
                        $dimensions = @getimagesize($thumbFile);
                        $actualDimensions = $dimensions ? sprintf('%dx%d', $dimensions[0], $dimensions[1]) : 'N/A';
                        $statusText = in_array('thumb', $generatedImages) ? '<fg=green>✓ (généré)</>' : '<fg=green>✓</>';
                        $table->addRow([
                            'thumb',
                            $statusText,
                            basename($thumbFile),
                            sprintf('%dx%d', $imageTypeData['width'], $imageTypeData['height']),
                            $actualDimensions,
                            $this->formatBytes($fileSize)
                        ]);
                    }
                } else {
                    $missingImages[] = 'thumb';
                    $table->addRow([
                        'thumb',
                        '<fg=red>✗</>',
                        basename($thumbFile),
                        sprintf('%dx%d', $imageTypeData['width'], $imageTypeData['height']),
                        'N/A',
                        'N/A'
                    ]);
                }

                // Format _thumb-category_default.jpg
                $thumbTypeFile = $imgDir . $entityId . '_thumb-' . $typeName . '.jpg';
                $totalExpected++;

                $thumbTypeExists = file_exists($thumbTypeFile);

                // Générer si nécessaire
                if (!$thumbTypeExists && $generate) {
                    if (ImageManager::resize(
                        $sourceFile,
                        $thumbTypeFile,
                        (int) $imageTypeData['width'],
                        (int) $imageTypeData['height']
                    )) {
                        $thumbTypeExists = true;
                        $generatedImages[] = 'thumb-' . $typeName;
                    } else {
                        $generationErrors[] = 'thumb-' . $typeName;
                    }
                }

                if ($thumbTypeExists) {
                    $totalFound++;
                    if ($verbose) {
                        $fileSize = filesize($thumbTypeFile);
                        $dimensions = @getimagesize($thumbTypeFile);
                        $actualDimensions = $dimensions ? sprintf('%dx%d', $dimensions[0], $dimensions[1]) : 'N/A';
                        $statusText = in_array('thumb-' . $typeName, $generatedImages) ? '<fg=green>✓ (généré)</>' : '<fg=green>✓</>';
                        $table->addRow([
                            'thumb-' . $typeName,
                            $statusText,
                            basename($thumbTypeFile),
                            sprintf('%dx%d', $imageTypeData['width'], $imageTypeData['height']),
                            $actualDimensions,
                            $this->formatBytes($fileSize)
                        ]);
                    }
                } else {
                    $missingImages[] = 'thumb-' . $typeName;
                    $table->addRow([
                        'thumb-' . $typeName,
                        '<fg=red>✗</>',
                        basename($thumbTypeFile),
                        sprintf('%dx%d', $imageTypeData['width'], $imageTypeData['height']),
                        'N/A',
                        'N/A'
                    ]);
                }
            }
        }

        if (!$silent) {
            $table->render();

            // Résumé
            $io->newLine();
            $io->section('Résumé');

            $percentage = $totalExpected > 0 ? round(($totalFound / $totalExpected) * 100, 2) : 0;

            // Afficher les images générées
            if (!empty($generatedImages)) {
                $io->success(sprintf('%d image(s) générée(s) avec succès:', count($generatedImages)));
                foreach ($generatedImages as $generated) {
                    $io->text('  ✓ ' . $generated);
                }
                $io->newLine();
            }

            // Afficher les erreurs de génération
            if (!empty($generationErrors)) {
                $io->error(sprintf('%d erreur(s) lors de la génération:', count($generationErrors)));
                foreach ($generationErrors as $error) {
                    $io->text('  ✗ ' . $error);
                }
                $io->newLine();
            }

            if ($totalFound === $totalExpected) {
                $io->success(sprintf('Toutes les images sont générées (%d/%d) - 100%%', $totalFound, $totalExpected));
            } else {
                $io->warning(sprintf('Images existantes: %d/%d - %.2f%%', $totalFound, $totalExpected, $percentage));

                if (!empty($missingImages)) {
                    $io->text('Images manquantes:');
                    foreach ($missingImages as $missing) {
                        $io->text('  - ' . $missing);
                    }
                }

                if (!$generate) {
                    $io->newLine();
                    $io->note(sprintf(
                        'Pour régénérer les images manquantes, exécutez:%s./regenerate.php ldimagegeneration:verify-images --type=%s --entity-id=%d --generate',
                        PHP_EOL,
                        $type,
                        $entityId
                    ));
                }
            }
        }

        // Stocker les statistiques pour le traitement batch
        $this->lastProcessStats = [
            'missing' => count($missingImages),
            'generated' => count($generatedImages),
            'errors' => count($generationErrors),
        ];

        return ($totalFound === $totalExpected) ? Command::SUCCESS : Command::FAILURE;
    }

    private function getEntities(array $config): array
    {
        $class = $config['class'];
        $tableName = $class::$definition['table'];
        $primaryKey = $class::$definition['primary'];

        $sql = new \DbQuery();
        $sql->select($primaryKey);
        $sql->from($tableName);

        $results = \Db::getInstance()->executeS($sql);

        if (!$results) {
            return [];
        }

        return array_map(function($row) use ($class, $primaryKey) {
            return new $class($row[$primaryKey]);
        }, $results);
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1073741824) {
            return number_format($bytes / 1073741824, 2) . ' GB';
        } elseif ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 2) . ' MB';
        } elseif ($bytes >= 1024) {
            return number_format($bytes / 1024, 2) . ' KB';
        } else {
            return $bytes . ' B';
        }
    }
}
