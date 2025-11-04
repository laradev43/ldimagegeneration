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
use Symfony\Component\Console\Question\ConfirmationQuestion;
use Category;
use Manufacturer;
use Supplier;
use Store;
use Product;
use Image;
use ImageType;

class CleanImagesCommand extends Command
{
    private const ENTITY_TYPES = [
        'products' => [
            'class' => Product::class,
            'dir_constant' => '_PS_PRODUCT_IMG_DIR_',
            'image_types' => 'products',
            'use_image_class' => true,
        ],
        'categories' => [
            'class' => Category::class,
            'dir_constant' => '_PS_CAT_IMG_DIR_',
            'image_types' => 'categories',
            'use_image_class' => false,
        ],
        'manufacturers' => [
            'class' => Manufacturer::class,
            'dir_constant' => '_PS_MANU_IMG_DIR_',
            'image_types' => 'manufacturers',
            'use_image_class' => false,
        ],
        'suppliers' => [
            'class' => Supplier::class,
            'dir_constant' => '_PS_SUPP_IMG_DIR_',
            'image_types' => 'suppliers',
            'use_image_class' => false,
        ],
        'stores' => [
            'class' => Store::class,
            'dir_constant' => '_PS_STORE_IMG_DIR_',
            'image_types' => 'stores',
            'use_image_class' => false,
        ],
    ];

    protected function configure()
    {
        $this
            ->setName('ldimagegeneration:clean-images')
            ->setDescription('Supprime les miniatures générées (conserve les images originales)')
            ->addOption(
                'type',
                't',
                InputOption::VALUE_REQUIRED,
                'Type d\'entité (products, categories, manufacturers, suppliers, stores, all)'
            )
            ->addOption(
                'entity-id',
                'e',
                InputOption::VALUE_OPTIONAL,
                'ID de l\'entité spécifique à nettoyer'
            )
            ->addOption(
                'image-type',
                'i',
                InputOption::VALUE_OPTIONAL,
                'Type d\'image spécifique à supprimer (small_default, medium_default, etc.)'
            )
            ->addOption(
                'dry-run',
                'd',
                InputOption::VALUE_NONE,
                'Afficher les fichiers qui seraient supprimés sans les supprimer'
            )
            ->addOption(
                'force',
                'f',
                InputOption::VALUE_NONE,
                'Forcer la suppression sans confirmation'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $type = $input->getOption('type');
        $entityId = $input->getOption('entity-id');
        $imageType = $input->getOption('image-type');
        $dryRun = $input->getOption('dry-run');
        $force = $input->getOption('force');

        if (!$type) {
            $io->error('Le paramètre --type est requis. Valeurs possibles: products, categories, manufacturers, suppliers, stores, all');
            return Command::FAILURE;
        }

        $types = [];
        if ($type === 'all') {
            $types = array_keys(self::ENTITY_TYPES);
        } else {
            if (!isset(self::ENTITY_TYPES[$type])) {
                $io->error("Type d'entité invalide. Valeurs possibles: " . implode(', ', array_keys(self::ENTITY_TYPES)) . ', all');
                return Command::FAILURE;
            }
            $types = [$type];
        }

        $io->title('Nettoyage des miniatures générées');

        if ($dryRun) {
            $io->note('Mode DRY-RUN: Aucun fichier ne sera supprimé');
        }

        $totalDeleted = 0;
        $totalSize = 0;

        foreach ($types as $currentType) {
            $config = self::ENTITY_TYPES[$currentType];

            $io->section("Traitement de : {$currentType}");

            // Récupérer les types d'images
            $imageTypes = ImageType::getImagesTypes($config['image_types']);

            if ($imageType) {
                $imageTypes = array_filter($imageTypes, function($imgType) use ($imageType) {
                    return $imgType['name'] === $imageType;
                });

                if (empty($imageTypes)) {
                    $io->warning("Le type d'image '{$imageType}' n'existe pas pour {$currentType}.");
                    continue;
                }
            }

            if (empty($imageTypes)) {
                $io->warning("Aucun type d'image configuré pour {$currentType}.");
                continue;
            }

            $io->text(sprintf('Types d\'images à supprimer: %s', implode(', ', array_column($imageTypes, 'name'))));

            // Collecter les fichiers à supprimer
            $filesToDelete = [];

            if ($config['use_image_class']) {
                // Pour les produits, utiliser la classe Image
                $filesToDelete = $this->collectProductImages($config, $entityId, $imageTypes, $io);
            } else {
                // Pour les autres entités
                $filesToDelete = $this->collectEntityImages($config, $entityId, $imageTypes, $io);
            }

            if (empty($filesToDelete)) {
                $io->text('Aucun fichier à supprimer.');
                continue;
            }

            $io->text(sprintf('Fichiers trouvés: %d', count($filesToDelete)));

            if ($dryRun) {
                $io->listing(array_slice($filesToDelete, 0, 20));
                if (count($filesToDelete) > 20) {
                    $io->text(sprintf('... et %d autres fichiers', count($filesToDelete) - 20));
                }

                $size = array_sum(array_map('filesize', $filesToDelete));
                $io->text(sprintf('Espace disque qui serait libéré: %s', $this->formatBytes($size)));
                $totalSize += $size;
            } else {
                // Demander confirmation
                if (!$force && !$io->confirm(
                    sprintf('Voulez-vous vraiment supprimer %d fichiers ?', count($filesToDelete)),
                    false
                )) {
                    $io->text('Opération annulée.');
                    continue;
                }

                $progressBar = $io->createProgressBar(count($filesToDelete));
                $progressBar->start();

                $deleted = 0;
                $size = 0;
                foreach ($filesToDelete as $file) {
                    if (file_exists($file)) {
                        $size += filesize($file);
                        if (@unlink($file)) {
                            $deleted++;
                        }
                    }
                    $progressBar->advance();
                }

                $progressBar->finish();
                $io->newLine(2);

                $io->success(sprintf('%d fichiers supprimés (%s libérés)', $deleted, $this->formatBytes($size)));
                $totalDeleted += $deleted;
                $totalSize += $size;
            }
        }

        if (count($types) > 1) {
            $io->newLine();
            if ($dryRun) {
                $io->info(sprintf('Total: Espace qui serait libéré: %s', $this->formatBytes($totalSize)));
            } else {
                $io->info(sprintf('Total: %d fichiers supprimés (%s libérés)', $totalDeleted, $this->formatBytes($totalSize)));
            }
        }

        return Command::SUCCESS;
    }

    private function collectProductImages(array $config, $entityId, array $imageTypes, SymfonyStyle $io): array
    {
        $files = [];
        $imgDir = constant($config['dir_constant']);

        if ($entityId) {
            $product = new Product((int) $entityId);
            if (!$product->id) {
                $io->error("Le produit avec l'ID {$entityId} n'existe pas.");
                return [];
            }
            $products = [$product];
        } else {
            $productIds = Product::getProducts(
                (int) \Configuration::get('PS_LANG_DEFAULT'),
                0,
                999999,
                'id_product',
                'ASC',
                false,
                true
            );
            $products = array_map(function($p) {
                return new Product($p['id_product']);
            }, $productIds);
        }

        foreach ($products as $product) {
            $images = Image::getImages((int) \Configuration::get('PS_LANG_DEFAULT'), $product->id);

            foreach ($images as $image) {
                $imageObj = new Image($image['id_image']);

                foreach ($imageTypes as $imageTypeData) {
                    $file = $imgDir . $imageObj->getExistingImgPath() . '-' .
                            stripslashes($imageTypeData['name']) . '.jpg';

                    if (file_exists($file)) {
                        $files[] = $file;
                    }
                }
            }
        }

        return $files;
    }

    private function collectEntityImages(array $config, $entityId, array $imageTypes, SymfonyStyle $io): array
    {
        $files = [];
        $imgDir = constant($config['dir_constant']);
        $class = $config['class'];

        if ($entityId) {
            $entity = new $class((int) $entityId);
            if (!$entity->id) {
                $io->error("L'entité avec l'ID {$entityId} n'existe pas.");
                return [];
            }
            $entities = [$entity];
        } else {
            $tableName = $class::$definition['table'];
            $primaryKey = $class::$definition['primary'];

            $sql = new \DbQuery();
            $sql->select($primaryKey);
            $sql->from($tableName);

            $results = \Db::getInstance()->executeS($sql);

            if (!$results) {
                return [];
            }

            $entities = array_map(function($row) use ($class, $primaryKey) {
                return new $class($row[$primaryKey]);
            }, $results);
        }

        foreach ($entities as $entity) {
            foreach ($imageTypes as $imageTypeData) {
                $file = $imgDir . $entity->id . '-' .
                        stripslashes($imageTypeData['name']) . '.jpg';

                if (file_exists($file)) {
                    $files[] = $file;
                }
            }
        }

        return $files;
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
