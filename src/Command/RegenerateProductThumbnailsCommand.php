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
use Product;
use Image;
use ImageType;
use ImageManager;

class RegenerateProductThumbnailsCommand extends Command
{
    protected function configure()
    {
        $this
            ->setName('ldimagegeneration:regenerate-thumbnails')
            ->setDescription('Régénère les miniatures des produits (basé sur la table ps_image)')
            ->addOption(
                'product-id',
                'p',
                InputOption::VALUE_OPTIONAL,
                'ID du produit spécifique à régénérer'
            )
            ->addOption(
                'image-type',
                't',
                InputOption::VALUE_OPTIONAL,
                'Type d\'image spécifique (home_default, cart_default, small_default, etc.)'
            )
            ->addOption(
                'limit',
                'l',
                InputOption::VALUE_OPTIONAL,
                'Nombre maximum de produits à traiter',
                0
            )
            ->addOption(
                'only-missing',
                'm',
                InputOption::VALUE_NONE,
                'Régénérer uniquement les images manquantes'
            );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $productId = $input->getOption('product-id');
        $imageType = $input->getOption('image-type');
        $limit = (int) $input->getOption('limit');
        $onlyMissing = $input->getOption('only-missing');

        $io->title('Régénération des miniatures de produits');

        if ($onlyMissing) {
            $io->note('Mode: Régénération uniquement des images manquantes');
        }

        // Récupérer les types d'images
        $imageTypes = ImageType::getImagesTypes('products');

        if ($imageType) {
            $imageTypes = array_filter($imageTypes, function($type) use ($imageType) {
                return $type['name'] === $imageType;
            });

            if (empty($imageTypes)) {
                $io->error("Le type d'image '{$imageType}' n'existe pas.");
                return Command::FAILURE;
            }
        }

        // Récupérer les images directement depuis la table ps_image
        $sql = new \DbQuery();
        $sql->select('id_image, id_product');
        $sql->from('image');

        if ($productId) {
            $product = new Product((int) $productId);
            if (!$product->id) {
                $io->error("Le produit avec l'ID {$productId} n'existe pas.");
                return Command::FAILURE;
            }
            $sql->where('id_product = ' . (int) $productId);
        }

        $sql->orderBy('id_image ASC');

        if ($limit > 0 && !$productId) {
            $sql->limit($limit);
        }

        $imageRecords = \Db::getInstance()->executeS($sql);

        if (empty($imageRecords)) {
            $io->warning('Aucune image trouvée en base de données.');
            return Command::SUCCESS;
        }

        $io->text(sprintf('Nombre d\'images à traiter: %d', count($imageRecords)));
        $io->text(sprintf('Types d\'images: %s', implode(', ', array_column($imageTypes, 'name'))));
        $io->newLine();

        $progressBar = $io->createProgressBar(count($imageRecords));
        $progressBar->start();

        $successCount = 0;
        $errorCount = 0;
        $skippedCount = 0;
        $errors = [];

        foreach ($imageRecords as $imageRecord) {
            try {
                $imageObj = new Image($imageRecord['id_image']);

                if (!$imageObj->id) {
                    $errors[] = "Image ID {$imageRecord['id_image']} introuvable (orpheline en BDD)";
                    $errorCount++;
                    $progressBar->advance();
                    continue;
                }

                $imgDir = \defined('_PS_PRODUCT_IMG_DIR_') ? \constant('_PS_PRODUCT_IMG_DIR_') : \constant('_PS_PROD_IMG_DIR_');
                $sourceFile = $imgDir . $imageObj->getExistingImgPath() . '.jpg';

                if (!file_exists($sourceFile)) {
                    $errors[] = "Image source introuvable pour image ID {$imageObj->id}: {$sourceFile}";
                    $errorCount++;
                    $progressBar->advance();
                    continue;
                }

                foreach ($imageTypes as $imageType) {
                    $destFile = $imgDir . $imageObj->getExistingImgPath() . '-' .
                                stripslashes($imageType['name']) . '.jpg';

                    // Si only-missing est activé, vérifier si l'image existe déjà
                    if ($onlyMissing) {
                        if (file_exists($destFile)) {
                            $skippedCount++;
                            continue;
                        }
                        // Debug: Décommenter pour voir les images manquantes dans error_log
                        // error_log("[ldimagegeneration] Missing image detected: $destFile");
                    }

                    if (!ImageManager::resize(
                        $sourceFile,
                        $destFile,
                        (int) $imageType['width'],
                        (int) $imageType['height']
                    )) {
                        $errors[] = "Échec de génération pour image ID {$imageObj->id}, type {$imageType['name']}";
                        $errorCount++;
                    } else {
                        $successCount++;
                    }
                }
            } catch (\Exception $e) {
                $errors[] = "Erreur pour image ID {$imageRecord['id_image']}: " . $e->getMessage();
                $errorCount++;
            }

            $progressBar->advance();
        }

        $progressBar->finish();
        $io->newLine(2);

        // Afficher les résultats
        $io->success(sprintf('Régénération terminée: %d miniatures créées', $successCount));

        if ($onlyMissing && $skippedCount > 0) {
            $io->info(sprintf('%d miniatures déjà existantes (ignorées)', $skippedCount));
        }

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
}
