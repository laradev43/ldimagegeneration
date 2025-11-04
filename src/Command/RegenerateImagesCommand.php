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
use Category;
use Manufacturer;
use Supplier;
use Store;
use ImageType;
use ImageManager;

class RegenerateImagesCommand extends Command
{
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
            ->setName('ldimagegeneration:regenerate-images')
            ->setDescription('Régénère les miniatures des catégories, fabricants, fournisseurs et magasins')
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
                'ID de l\'entité spécifique à régénérer'
            )
            ->addOption(
                'image-type',
                'i',
                InputOption::VALUE_OPTIONAL,
                'Type d\'image spécifique (small_default, medium_default, etc.)'
            )
            ->addOption(
                'limit',
                'l',
                InputOption::VALUE_OPTIONAL,
                'Nombre maximum d\'entités à traiter',
                0
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $type = $input->getOption('type');
        $entityId = $input->getOption('entity-id');
        $imageType = $input->getOption('image-type');
        $limit = (int) $input->getOption('limit');

        if (!$type) {
            $io->error('Le paramètre --type est requis. Valeurs possibles: categories, manufacturers, suppliers, stores');
            return Command::FAILURE;
        }

        if (!isset(self::ENTITY_TYPES[$type])) {
            $io->error("Type d'entité invalide. Valeurs possibles: " . implode(', ', array_keys(self::ENTITY_TYPES)));
            return Command::FAILURE;
        }

        $config = self::ENTITY_TYPES[$type];
        $io->title("Régénération des miniatures de {$type}");

        // Récupérer les types d'images
        $imageTypes = ImageType::getImagesTypes($config['image_types']);

        if ($imageType) {
            $imageTypes = array_filter($imageTypes, function($imgType) use ($imageType) {
                return $imgType['name'] === $imageType;
            });

            if (empty($imageTypes)) {
                $io->error("Le type d'image '{$imageType}' n'existe pas pour {$type}.");
                return Command::FAILURE;
            }
        }

        if (empty($imageTypes)) {
            $io->warning("Aucun type d'image n'est configuré pour {$type}.");
            return Command::SUCCESS;
        }

        // Récupérer les entités
        $entities = $this->getEntities($config, $entityId, $limit, $io);

        if (empty($entities)) {
            $io->warning("Aucune entité à traiter.");
            return Command::SUCCESS;
        }

        $io->text(sprintf('Nombre d\'entités à traiter: %d', count($entities)));
        $io->text(sprintf('Types d\'images: %s', implode(', ', array_column($imageTypes, 'name'))));
        $io->newLine();

        $progressBar = $io->createProgressBar(count($entities));
        $progressBar->start();

        $successCount = 0;
        $errorCount = 0;
        $errors = [];

        $imgDir = constant($config['dir_constant']);

        foreach ($entities as $entity) {
            try {
                $idField = $config['id_field'];
                $entityIdValue = $entity->$idField;
                $sourceFile = $imgDir . $entityIdValue . '.jpg';

                if (!file_exists($sourceFile)) {
                    $errors[] = "Image source introuvable pour {$type} ID {$entityIdValue}: {$sourceFile}";
                    $errorCount++;
                    $progressBar->advance();
                    continue;
                }

                foreach ($imageTypes as $imageTypeData) {
                    $destFile = $imgDir . $entityIdValue . '-' .
                                stripslashes($imageTypeData['name']) . '.jpg';

                    if (!ImageManager::resize(
                        $sourceFile,
                        $destFile,
                        (int) $imageTypeData['width'],
                        (int) $imageTypeData['height']
                    )) {
                        $errors[] = "Échec de génération pour {$type} ID {$entityIdValue}, type {$imageTypeData['name']}";
                        $errorCount++;
                    } else {
                        $successCount++;
                    }

                    // Générer les formats thumb pour les catégories (uniquement pour category_default)
                    if ($type === 'categories' && $imageTypeData['name'] === 'category_default') {
                        // Format _thumb.jpg
                        $thumbFile = $imgDir . $entityIdValue . '_thumb.jpg';
                        if (!ImageManager::resize(
                            $sourceFile,
                            $thumbFile,
                            (int) $imageTypeData['width'],
                            (int) $imageTypeData['height']
                        )) {
                            $errors[] = "Échec de génération thumb pour {$type} ID {$entityIdValue}";
                            $errorCount++;
                        } else {
                            $successCount++;
                        }

                        // Format _thumb-category_default.jpg
                        $thumbTypeFile = $imgDir . $entityIdValue . '_thumb-' .
                                        stripslashes($imageTypeData['name']) . '.jpg';
                        if (!ImageManager::resize(
                            $sourceFile,
                            $thumbTypeFile,
                            (int) $imageTypeData['width'],
                            (int) $imageTypeData['height']
                        )) {
                            $errors[] = "Échec de génération thumb-{$imageTypeData['name']} pour {$type} ID {$entityIdValue}";
                            $errorCount++;
                        } else {
                            $successCount++;
                        }
                    }
                }
            } catch (\Exception $e) {
                $errors[] = "Erreur pour {$type} ID {$entityIdValue}: " . $e->getMessage();
                $errorCount++;
            }

            $progressBar->advance();
        }

        $progressBar->finish();
        $io->newLine(2);

        // Afficher les résultats
        $io->success(sprintf('Régénération terminée: %d miniatures créées', $successCount));

        if ($errorCount > 0) {
            $io->warning(sprintf('%d erreurs rencontrées', $errorCount));

            if (!empty($errors)) {
                $io->section('Détails des erreurs');
                foreach (array_slice($errors, 0, 20) as $error) {
                    $io->text('- ' . $error);
                }

                if (count($errors) > 20) {
                    $io->text(sprintf('... et %d autres erreurs', count($errors) - 20));
                }
            }
        }

        return $errorCount > 0 ? Command::FAILURE : Command::SUCCESS;
    }

    private function getEntities(array $config, $entityId, int $limit, SymfonyStyle $io): array
    {
        $class = $config['class'];

        if ($entityId) {
            $entity = new $class((int) $entityId);
            if (!$entity->id) {
                $io->error("L'entité avec l'ID {$entityId} n'existe pas.");
                return [];
            }
            return [$entity];
        }

        // Récupérer toutes les entités
        // Utiliser le champ primary de la définition de la table
        $tableName = $class::$definition['table'];
        $primaryKey = $class::$definition['primary'];

        $sql = new \DbQuery();
        $sql->select($primaryKey);
        $sql->from($tableName);

        if ($limit > 0) {
            $sql->limit($limit);
        }

        $results = \Db::getInstance()->executeS($sql);

        if (!$results) {
            return [];
        }

        return array_map(function($row) use ($class, $primaryKey) {
            return new $class($row[$primaryKey]);
        }, $results);
    }
}
